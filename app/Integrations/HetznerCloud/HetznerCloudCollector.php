<?php

namespace App\Integrations\HetznerCloud;

use IacMan\Contracts\Collector;
use IacMan\Data\DiscoveredResource;
use IacMan\Data\InstanceConfig;
use IacMan\Support\PickFields;
use Illuminate\Support\Facades\Http;

/**
 * Hetzner Cloud: servers, volumes, load balancers, floating and primary IPs of one project.
 * The monthly cost is the net (excl. VAT) price of the API for the location of the resource.
 *
 * Every list is read to its last page or the whole pass fails: the caller concludes that a
 * resource is gone from an answer that does not have it, so a partial list is worse than none.
 */
final class HetznerCloudCollector implements Collector
{
    private const ENDPOINT = 'https://api.hetzner.cloud/v1';

    private const PER_PAGE = 50;

    /** Far beyond any real project: only a pagination that never ends gets here. */
    private const MAX_PAGES = 200;

    private const TIMEOUT_SECONDS = 30;

    /** Fields that `raw` keeps, per type: inventory data only, never what the API may add next to it. */
    private const RAW_SERVER = [
        'id', 'name', 'status', 'created', 'labels', 'rescue_enabled', 'locked', 'backup_window', 'primary_disk_size',
        'protection.delete', 'protection.rebuild', 'image.name', 'image.os_flavor', 'image.os_version',
        'datacenter.name', 'datacenter.location.name', 'location.name',
        'server_type.name', 'server_type.description', 'server_type.cores', 'server_type.memory',
        'server_type.disk', 'server_type.cpu_type', 'server_type.architecture',
        'public_net.ipv4.ip', 'public_net.ipv6.ip', 'private_net.*.network', 'private_net.*.ip',
        'volumes', 'load_balancers',
    ];

    private const RAW_VOLUME = ['id', 'name', 'status', 'created', 'labels', 'size', 'format', 'server', 'location.name', 'protection.delete'];

    private const RAW_LOAD_BALANCER = [
        'id', 'name', 'created', 'labels', 'location.name', 'load_balancer_type.name',
        'public_net.ipv4.ip', 'public_net.ipv6.ip', 'algorithm.type', 'protection.delete',
    ];

    private const RAW_FLOATING_IP = ['id', 'name', 'description', 'type', 'ip', 'created', 'labels', 'blocked', 'server', 'home_location.name', 'protection.delete'];

    private const RAW_PRIMARY_IP = [
        'id', 'name', 'type', 'ip', 'created', 'labels', 'blocked', 'assignee_id', 'assignee_type', 'auto_delete',
        'location.name', 'datacenter.name', 'datacenter.location.name', 'protection.delete',
    ];

    public function __construct(private readonly InstanceConfig $instance) {}

    public function discover(): array
    {
        $pricing = $this->get('/pricing')['pricing'] ?? null;
        if (! is_array($pricing)) {
            throw new \RuntimeException('Hetzner Cloud: the pricing answer has no "pricing" object.');
        }

        return [
            ...array_map(fn (array $item) => $this->server($item), $this->all('/servers', 'servers')),
            ...array_map(fn (array $item) => $this->volume($item, $pricing), $this->all('/volumes', 'volumes')),
            ...array_map(fn (array $item) => $this->loadBalancer($item), $this->all('/load_balancers', 'load_balancers')),
            ...array_map(fn (array $item) => $this->floatingIp($item, $pricing), $this->all('/floating_ips', 'floating_ips')),
            ...array_map(fn (array $item) => $this->primaryIp($item), $this->all('/primary_ips', 'primary_ips')),
        ];
    }

    /**
     * One list, all its pages, as a flat list of items.
     *
     * @return list<array<string, mixed>>
     */
    private function all(string $path, string $key): array
    {
        $items = [];
        $page = 1;
        $total = null;

        do {
            if ($page > self::MAX_PAGES) {
                throw new \RuntimeException("Hetzner Cloud {$path}: more than ".self::MAX_PAGES.' pages, the pagination does not end.');
            }

            $answer = $this->get($path, ['page' => $page, 'per_page' => self::PER_PAGE]);
            $batch = $answer[$key] ?? null;
            $pagination = $answer['meta']['pagination'] ?? null;

            if (! is_array($batch) || ! array_is_list($batch) || ! is_array($pagination)) {
                throw new \RuntimeException("Hetzner Cloud {$path}: page {$page} has no \"{$key}\" list or no pagination.");
            }

            foreach ($batch as $item) {
                if (! is_array($item) || ! isset($item['id']) || ! is_scalar($item['id'])) {
                    throw new \RuntimeException("Hetzner Cloud {$path}: an item of page {$page} has no id.");
                }
                $items[] = $item;
            }

            $total = $pagination['total_entries'] ?? $total;
            $next = $pagination['next_page'] ?? null;

            if ($next !== null && (! is_int($next) || $next <= $page)) {
                throw new \RuntimeException("Hetzner Cloud {$path}: page {$page} points to page ".json_encode($next).'.');
            }

            $page = $next;
        } while ($page !== null);

        // Something added or removed between two pages would also land here: the next pass is clean.
        if (is_int($total) && $total !== count($items)) {
            throw new \RuntimeException("Hetzner Cloud {$path}: ".count($items)." items read, the API announces {$total}.");
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        $answer = Http::withToken($this->instance->require('TOKEN'))
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->get(self::ENDPOINT.$path, $query)
            ->throw()
            ->json();

        if (! is_array($answer)) {
            throw new \RuntimeException("Hetzner Cloud {$path}: the answer is not a JSON object.");
        }

        return $answer;
    }

    /**
     * @param  list<array<string, mixed>>  $prices  one entry per location
     */
    private function monthlyByLocation(array $prices, ?string $location): ?float
    {
        foreach ($prices as $price) {
            if (($price['location'] ?? null) === $location) {
                return $this->net($price['price_monthly'] ?? null);
            }
        }

        return isset($prices[0]) ? $this->net($prices[0]['price_monthly'] ?? null) : null;
    }

    private function net(mixed $price): ?float
    {
        $net = is_array($price) ? ($price['net'] ?? null) : null;

        return is_numeric($net) ? (float) $net : null;
    }

    /** @param  array<string, mixed>  $item */
    private function server(array $item): DiscoveredResource
    {
        $location = data_get($item, 'location.name') ?? data_get($item, 'datacenter.location.name');

        return DiscoveredResource::fromArray([
            'external_id' => (string) $item['id'], 'type' => 'cloud_server',
            'name' => $item['name'] ?? null, 'status' => $item['status'] ?? null, 'region' => $location,
            'ipv4' => data_get($item, 'public_net.ipv4.ip'), 'ipv6' => data_get($item, 'public_net.ipv6.ip'),
            'specs' => [
                'server_type' => data_get($item, 'server_type.name'),
                'cores' => data_get($item, 'server_type.cores'),
                'ram_gb' => data_get($item, 'server_type.memory'),
                'disk_gb' => data_get($item, 'server_type.disk'),
            ],
            'monthly_cost' => $this->monthlyByLocation(data_get($item, 'server_type.prices', []), $location),
            'currency' => 'EUR', 'cost_source' => 'hetzner_api', 'raw' => PickFields::from($item, self::RAW_SERVER),
        ]);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $pricing
     */
    private function volume(array $item, array $pricing): DiscoveredResource
    {
        $size = (float) ($item['size'] ?? 0);
        $perGb = (float) data_get($pricing, 'volume.price_per_gb_month.net');

        return DiscoveredResource::fromArray([
            'external_id' => (string) $item['id'], 'type' => 'volume',
            'name' => $item['name'] ?? null, 'status' => $item['status'] ?? null,
            'region' => data_get($item, 'location.name'),
            'specs' => ['size_gb' => $size, 'format' => $item['format'] ?? null, 'server' => $item['server'] ?? null],
            'monthly_cost' => $perGb ? round($size * $perGb, 2) : null,
            'currency' => 'EUR', 'cost_source' => 'hetzner_api', 'raw' => PickFields::from($item, self::RAW_VOLUME),
        ]);
    }

    /** @param  array<string, mixed>  $item */
    private function loadBalancer(array $item): DiscoveredResource
    {
        $location = data_get($item, 'location.name');

        return DiscoveredResource::fromArray([
            'external_id' => (string) $item['id'], 'type' => 'load_balancer',
            'name' => $item['name'] ?? null, 'region' => $location,
            'ipv4' => data_get($item, 'public_net.ipv4.ip'), 'ipv6' => data_get($item, 'public_net.ipv6.ip'),
            'specs' => ['lb_type' => data_get($item, 'load_balancer_type.name')],
            'monthly_cost' => $this->monthlyByLocation(data_get($item, 'load_balancer_type.prices', []), $location),
            'currency' => 'EUR', 'cost_source' => 'hetzner_api', 'raw' => PickFields::from($item, self::RAW_LOAD_BALANCER),
        ]);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $pricing
     */
    private function floatingIp(array $item, array $pricing): DiscoveredResource
    {
        return DiscoveredResource::fromArray([
            'external_id' => (string) $item['id'], 'type' => 'floating_ip',
            'name' => ($item['name'] ?? null) ?: ($item['ip'] ?? null),
            'status' => ($item['blocked'] ?? false) ? 'blocked' : 'active',
            'region' => data_get($item, 'home_location.name'),
            'ipv4' => ($item['type'] ?? '') === 'ipv4' ? ($item['ip'] ?? null) : null,
            'ipv6' => ($item['type'] ?? '') === 'ipv6' ? ($item['ip'] ?? null) : null,
            'specs' => ['ip' => $item['ip'] ?? null, 'ip_type' => $item['type'] ?? null, 'server' => $item['server'] ?? null],
            'monthly_cost' => $this->floatingIpPrice($item, $pricing),
            'currency' => 'EUR', 'cost_source' => 'hetzner_api', 'raw' => PickFields::from($item, self::RAW_FLOATING_IP),
        ]);
    }

    /**
     * The price per type and location of `floating_ips`, or the single `floating_ip` price that
     * the API deprecated in its favour.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $pricing
     */
    private function floatingIpPrice(array $item, array $pricing): ?float
    {
        foreach (is_array($pricing['floating_ips'] ?? null) ? $pricing['floating_ips'] : [] as $byType) {
            if (is_array($byType) && ($byType['type'] ?? null) === ($item['type'] ?? null) && is_array($byType['prices'] ?? null)) {
                return $this->monthlyByLocation($byType['prices'], data_get($item, 'home_location.name')) ?: null;
            }
        }

        return $this->net(data_get($pricing, 'floating_ip.price_monthly')) ?: null;
    }

    /** @param  array<string, mixed>  $item */
    private function primaryIp(array $item): DiscoveredResource
    {
        return DiscoveredResource::fromArray([
            'external_id' => (string) $item['id'], 'type' => 'primary_ip',
            'name' => ($item['name'] ?? null) ?: ($item['ip'] ?? null),
            'status' => ($item['blocked'] ?? false) ? 'blocked' : 'active',
            // `datacenter` is what the API read before it removed that property.
            'region' => data_get($item, 'location.name') ?? data_get($item, 'datacenter.location.name'),
            'ipv4' => ($item['type'] ?? '') === 'ipv4' ? ($item['ip'] ?? null) : null,
            'ipv6' => ($item['type'] ?? '') === 'ipv6' ? ($item['ip'] ?? null) : null,
            'specs' => ['ip' => $item['ip'] ?? null, 'ip_type' => $item['type'] ?? null, 'assignee_id' => $item['assignee_id'] ?? null],
            // The API prices primary IPs per datacenter, not per address: that price is not read.
            'monthly_cost' => null,
            'cost_source' => 'hetzner_api', 'raw' => PickFields::from($item, self::RAW_PRIMARY_IP),
        ]);
    }
}
