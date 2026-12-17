<?php

namespace App\Integrations\Gandi;

use IacMan\Contracts\Collector;
use IacMan\Data\DiscoveredResource;
use IacMan\Data\InstanceConfig;
use IacMan\Support\PickFields;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Gandi: the domains and the certificates of one organization. Neither has a price in the
 * answer: the cost of a domain is typed by hand or read elsewhere.
 *
 * Every list is read to its last page or the whole pass fails, and so does a list the token is
 * not allowed to read (a certificate scope that was not granted): the caller concludes that a
 * resource is gone from an answer that does not have it, so a partial list is worse than none.
 */
final class GandiCollector implements Collector
{
    private const ENDPOINT = 'https://api.gandi.net/v5';

    private const PER_PAGE = 100;

    /** Far beyond any real organization: only a pagination that never ends gets here. */
    private const MAX_PAGES = 200;

    private const TIMEOUT_SECONDS = 30;

    /** Fields that `raw` keeps, per type: inventory data only, never the owner contacts or a certificate body. */
    private const RAW_DOMAIN = [
        'id', 'fqdn', 'tld', 'status', 'tags', 'sharing_id', 'autorenew', 'nameserver.current',
        'dates.created_at', 'dates.registry_created_at', 'dates.registry_ends_at', 'dates.updated_at',
    ];

    private const RAW_CERTIFICATE = [
        'id', 'cn', 'altnames', 'status', 'tags', 'sharing_id', 'provider',
        'package.name', 'package.name_label', 'package.type', 'package.type_label', 'package.wildcard', 'package.max_domains',
        'dates.created_at', 'dates.started_at', 'dates.ends_at', 'dates.subscription_ends_at', 'dates.updated_at',
    ];

    public function __construct(private readonly InstanceConfig $instance) {}

    public function discover(): array
    {
        return [
            ...array_map(fn (array $item) => $this->domain($item), $this->all('/domain/domains', 'fqdn')),
            ...$this->certificates($this->all('/certificate/issued-certs', 'cn')),
        ];
    }

    /**
     * One list, all its pages. The answer is a bare array and the total comes in the Total-Count
     * header: fewer items than announced, or more, fails the pass (something added or removed
     * between two pages would also land here: the next pass is clean).
     *
     * @param  string  $identity  the field every item must have
     * @return list<array<string, mixed>>
     */
    private function all(string $path, string $identity): array
    {
        $items = [];
        $total = null;

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->request($path, ['page' => $page, 'per_page' => self::PER_PAGE]);
            $batch = $response->json();
            $announced = $response->header('Total-Count');

            if (! is_array($batch) || ! array_is_list($batch) || ! ctype_digit($announced)) {
                throw new \RuntimeException("Gandi {$path}: page {$page} is not a list or has no Total-Count.");
            }

            foreach ($batch as $item) {
                if (! is_array($item) || ! isset($item[$identity]) || ! is_string($item[$identity]) || $item[$identity] === '') {
                    throw new \RuntimeException("Gandi {$path}: an item of page {$page} has no {$identity}.");
                }
                $items[] = $item;
            }

            $total = (int) $announced;

            if (count($items) >= $total) {
                break;
            }
            if ($batch === []) {
                throw new \RuntimeException("Gandi {$path}: page {$page} is empty, ".count($items)." items read, the API announces {$total}.");
            }
        }

        if ($total === null || count($items) !== $total) {
            throw new \RuntimeException("Gandi {$path}: ".count($items).' items read, the API announces '.json_encode($total).'.');
        }

        return $items;
    }

    /** @param  array<string, mixed>  $query */
    private function request(string $path, array $query): Response
    {
        $sharing = $this->instance->get('SHARING_ID');

        return Http::withToken($this->instance->require('TOKEN'))
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->get(self::ENDPOINT.$path, $sharing === null ? $query : [...$query, 'sharing_id' => $sharing])
            ->throw();
    }

    /** @param  array<string, mixed>  $item */
    private function domain(array $item): DiscoveredResource
    {
        $status = $item['status'] ?? null;

        // The list answers a boolean; the single-domain answer an object with `enabled`.
        $autorenew = $item['autorenew'] ?? null;
        $autorenew = is_array($autorenew) ? ($autorenew['enabled'] ?? false) : $autorenew;

        return DiscoveredResource::fromArray([
            'external_id' => $item['fqdn'], 'type' => 'domain', 'name' => $item['fqdn'],
            'status' => is_array($status) ? implode(',', $status) : $status,
            'region' => 'gandi',
            'specs' => [
                'registrar' => 'gandi',
                'expiration' => data_get($item, 'dates.registry_ends_at'),
                'creation' => data_get($item, 'dates.registry_created_at'),
                'autorenew' => $autorenew ? 'auto' : 'manual',
            ],
            'currency' => 'EUR', 'raw' => PickFields::from($item, self::RAW_DOMAIN),
        ]);
    }

    /**
     * One resource per common name: a renewal is a new certificate with the same name, and it
     * must update the same row instead of leaving a stale one. Of several certificates for a
     * name, the one that ends last is the current one; the Gandi id of it stays in `specs`.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<DiscoveredResource>
     */
    private function certificates(array $items): array
    {
        $latest = [];

        foreach ($items as $item) {
            $name = $item['cn'];
            $current = $latest[$name] ?? null;

            if ($current === null || (string) data_get($item, 'dates.ends_at') > (string) data_get($current, 'dates.ends_at')) {
                $latest[$name] = $item;
            }
        }

        return array_values(array_map(fn (array $item) => $this->certificate($item), $latest));
    }

    /** @param  array<string, mixed>  $item */
    private function certificate(array $item): DiscoveredResource
    {
        $package = $item['package'] ?? null;

        return DiscoveredResource::fromArray([
            'external_id' => 'cert:'.$item['cn'], 'type' => 'certificate', 'name' => $item['cn'],
            'status' => $item['status'] ?? null,
            'region' => 'gandi',
            'specs' => [
                'cn' => $item['cn'],
                'gandi_id' => $item['id'] ?? null,
                'package' => data_get($item, 'package.name_label') ?? data_get($item, 'package.type_label') ?? (is_string($package) ? $package : null),
                'expiration' => data_get($item, 'dates.ends_at'),
                'alt_names' => $item['altnames'] ?? null,
            ],
            'currency' => 'EUR', 'raw' => PickFields::from($item, self::RAW_CERTIFICATE),
        ]);
    }
}
