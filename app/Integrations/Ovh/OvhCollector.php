<?php

namespace App\Integrations\Ovh;

use IacMan\Contracts\Collector;
use IacMan\Data\DiscoveredResource;
use IacMan\Support\PickFields;
use Ovh\Api;

/**
 * OVH through the official SDK: VPS, dedicated servers and domain names of one account.
 *
 * The contractual end of a service (`serviceInfos`) is not the state of the machine: a
 * cancelled VPS stays `running` until it is deleted, and `service_status = expired` is the
 * signal that holds. The API gives no usable price: `monthly_cost` stays empty and is typed by
 * hand or read from invoices.
 *
 * Any failed call fails the whole pass. The caller concludes that a resource is gone from an
 * answer that does not have it, so a machine skipped because its own call failed would be
 * decommissioned.
 */
final class OvhCollector implements Collector
{
    /** Fields that `raw` keeps from a service, per type: inventory data only, never a contact e-mail. */
    private const RAW_VPS = [
        'name', 'displayName', 'state', 'zone', 'vcore', 'memoryLimit', 'offerType', 'cluster',
        'model.name', 'model.vcore', 'model.memory', 'model.disk', 'model.offer', 'model.version',
    ];

    private const RAW_DEDICATED = [
        'name', 'reverse', 'state', 'datacenter', 'ip', 'commercialRange', 'rack', 'os', 'region',
        'availabilityZone', 'serverId', 'supportLevel', 'linkSpeed', 'monitoring', 'professionalUse', 'powerState',
    ];

    private const RAW_SERVICE_INFOS = [
        'domain', 'status', 'serviceId', 'creation', 'expiration', 'engagedUpTo', 'contactAdmin', 'contactBilling',
        'contactTech', 'renew.automatic', 'renew.deleteAtExpiration', 'renew.forced', 'renew.period',
    ];

    public function __construct(private readonly Api $api) {}

    public function discover(): array
    {
        return [...$this->vps(), ...$this->dedicated(), ...$this->domains()];
    }

    /** @return list<DiscoveredResource> */
    private function vps(): array
    {
        $out = [];

        foreach ($this->names('/vps') as $name) {
            $vps = $this->object("/vps/{$name}");
            $info = $this->object("/vps/{$name}/serviceInfos");

            $ipv4 = $ipv6 = null;
            $ips = $this->names("/vps/{$name}/ips");
            foreach ($ips as $ip) {
                str_contains($ip, ':') ? ($ipv6 ??= $ip) : ($ipv4 ??= $ip);
            }

            $out[] = DiscoveredResource::fromArray([
                'external_id' => $name,
                'type' => 'vps',
                'name' => ($vps['displayName'] ?? null) ?: $name,
                'status' => $vps['state'] ?? null,
                'region' => $vps['zone'] ?? null,
                'ipv4' => $ipv4,
                'ipv6' => $ipv6,
                'specs' => [
                    'server_type' => data_get($vps, 'model.name'),
                    'cores' => data_get($vps, 'vcore') ?? data_get($vps, 'model.vcore'),
                    'ram_gb' => ($mb = data_get($vps, 'model.memory')) ? round($mb / 1024, 1) : null,
                    'disk_gb' => data_get($vps, 'model.disk'),
                    ...$this->contract($info),
                ],
                'monthly_cost' => null,
                'currency' => 'EUR',
                'raw' => [
                    ...PickFields::from($vps, self::RAW_VPS),
                    'ips' => $ips,
                    'serviceInfos' => PickFields::from($info, self::RAW_SERVICE_INFOS),
                ],
            ]);
        }

        return $out;
    }

    /** @return list<DiscoveredResource> */
    private function dedicated(): array
    {
        $out = [];

        foreach ($this->names('/dedicated/server') as $name) {
            $server = $this->object("/dedicated/server/{$name}");
            $info = $this->object("/dedicated/server/{$name}/serviceInfos");

            $out[] = DiscoveredResource::fromArray([
                'external_id' => $name,
                'type' => 'dedicated',
                'name' => ($server['reverse'] ?? null) ?: $name,
                'status' => $server['state'] ?? null,
                'region' => $server['datacenter'] ?? null,
                'ipv4' => $server['ip'] ?? null,
                'specs' => [
                    'server_type' => $server['commercialRange'] ?? null,
                    ...$this->contract($info),
                ],
                'monthly_cost' => null,
                'currency' => 'EUR',
                'raw' => [
                    ...PickFields::from($server, self::RAW_DEDICATED),
                    'serviceInfos' => PickFields::from($info, self::RAW_SERVICE_INFOS),
                ],
            ]);
        }

        return $out;
    }

    /**
     * Domain names, as resources of type `domain`.
     *
     * `/domain` lists what the account ADMINISTERS, not what it pays for: a domain can carry a
     * `contactBilling` other than the account's own identifier, when the customer pays its
     * renewal. `billing_contact` and `paid_by_us` are kept in the specs because without them
     * such a domain looks like a cost that nobody found.
     *
     * @return list<DiscoveredResource>
     */
    private function domains(): array
    {
        $names = $this->names('/domain');
        if ($names === []) {
            return [];
        }

        $nichandle = $this->object('/me')['nichandle'] ?? null;
        $out = [];

        foreach ($names as $name) {
            $info = $this->object("/domain/{$name}/serviceInfos");
            $billing = $info['contactBilling'] ?? null;

            $out[] = DiscoveredResource::fromArray([
                'external_id' => $name,
                'type' => 'domain',
                'name' => $name,
                'status' => $info['status'] ?? null,
                'region' => 'ovh',
                'specs' => [
                    'registrar' => 'ovh',
                    'expiration' => $info['expiration'] ?? null,
                    'renew_mode' => $this->renewMode($info),
                    // A cancellation scheduled for the end of the term: left to expire on purpose.
                    'delete_at_expiration' => (bool) data_get($info, 'renew.deleteAtExpiration'),
                    'service_status' => $info['status'] ?? null,
                    'creation' => $info['creation'] ?? null,
                    'billing_contact' => $billing,
                    // The contract id: `/services/{id}` gives the renewal price, the only one
                    // available when no recent invoice carries the domain.
                    'service_id' => $info['serviceId'] ?? null,
                    // null, not false, while our own identifier is unknown: an unknown must not
                    // read as "paid by the customer".
                    'paid_by_us' => $nichandle === null || $billing === null ? null : $billing === $nichandle,
                ],
                'monthly_cost' => null,
                'currency' => 'EUR',
                'raw' => ['name' => $name, 'serviceInfos' => PickFields::from($info, self::RAW_SERVICE_INFOS)],
            ]);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $info  the `serviceInfos` of a service
     * @return array{expiration: ?string, renew_mode: ?string, service_status: ?string}
     */
    private function contract(array $info): array
    {
        return [
            'expiration' => $info['expiration'] ?? null,
            'renew_mode' => isset($info['renew']) ? $this->renewMode($info) : null,
            'service_status' => $info['status'] ?? null,
        ];
    }

    /** @param  array<string, mixed>  $info */
    private function renewMode(array $info): string
    {
        return data_get($info, 'renew.automatic') ? 'auto' : 'manual';
    }

    /**
     * A list of service names.
     *
     * @return list<string>
     */
    private function names(string $path): array
    {
        $names = $this->api->get($path);

        if (! is_array($names) || ! array_is_list($names) || array_filter($names, fn ($name) => ! is_string($name) || $name === '') !== []) {
            throw new \RuntimeException("OVH {$path}: the answer is not a list of names.");
        }

        return $names;
    }

    /** @return array<string, mixed> */
    private function object(string $path): array
    {
        $object = $this->api->get($path);

        if (! is_array($object) || $object === [] || array_is_list($object)) {
            throw new \RuntimeException("OVH {$path}: the answer is not a JSON object.");
        }

        return $object;
    }
}
