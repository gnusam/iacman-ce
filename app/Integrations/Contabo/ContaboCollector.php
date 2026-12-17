<?php

namespace App\Integrations\Contabo;

use IacMan\Contracts\Collector;
use IacMan\Data\DiscoveredResource;
use IacMan\Data\InstanceConfig;
use IacMan\Support\PickFields;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Contabo: the VPS of one customer account, through OAuth2 (password grant) then
 * `GET /compute/instances`. The API has no price: the monthly cost stays empty and is typed by
 * hand or read from invoices. Every call carries a fresh `x-request-id`, which the API requires.
 *
 * The access token is asked for on every pass and kept in memory only. The list is read to its
 * last page or the whole pass fails: the caller concludes that a resource is gone from an answer
 * that does not have it, so a partial list is worse than none.
 */
final class ContaboCollector implements Collector
{
    private const AUTH_URL = 'https://auth.contabo.com/auth/realms/contabo/protocol/openid-connect/token';

    private const ENDPOINT = 'https://api.contabo.com/v1';

    private const PER_PAGE = 100;

    /** Far beyond any real account: only a pagination that never ends gets here. */
    private const MAX_PAGES = 200;

    private const TIMEOUT_SECONDS = 30;

    /** Fields that `raw` keeps: inventory data only, never the SSH keys, the MAC address or the default login. */
    private const RAW_INSTANCE = [
        'instanceId', 'name', 'displayName', 'dataCenter', 'region', 'regionName', 'productId', 'productName',
        'productType', 'osType', 'imageId', 'status', 'cpuCores', 'ramMb', 'diskMb', 'createdDate', 'cancelDate',
        'ipConfig.v4.ip', 'ipConfig.v6.ip', 'additionalIps.*.v4.ip', 'addOns',
    ];

    public function __construct(private readonly InstanceConfig $instance) {}

    public function discover(): array
    {
        $token = $this->token();

        return array_map(fn (array $item) => $this->vps($item), $this->all($token));
    }

    private function token(): string
    {
        $answer = Http::asForm()
            ->timeout(self::TIMEOUT_SECONDS)
            ->post(self::AUTH_URL, [
                'client_id' => $this->instance->require('CLIENT_ID'),
                'client_secret' => $this->instance->require('CLIENT_SECRET'),
                'username' => $this->instance->require('API_USER'),
                'password' => $this->instance->require('API_PASSWORD'),
                'grant_type' => 'password',
            ])
            ->throw()
            ->json();

        $token = is_array($answer) ? ($answer['access_token'] ?? null) : null;

        if (! is_string($token) || $token === '') {
            throw new \RuntimeException('Contabo: the OAuth2 answer has no access_token.');
        }

        return $token;
    }

    /**
     * The instances, all pages (the pagination starts at 1), checked against the announced total.
     *
     * @return list<array<string, mixed>>
     */
    private function all(string $token): array
    {
        $items = [];
        $page = 1;

        do {
            if ($page > self::MAX_PAGES) {
                throw new \RuntimeException('Contabo: more than '.self::MAX_PAGES.' pages, the pagination does not end.');
            }

            $answer = $this->page($token, $page);
            $batch = $answer['data'] ?? null;
            $pages = data_get($answer, '_pagination.totalPages');
            $total = data_get($answer, '_pagination.totalElements');

            if (! is_array($batch) || ! array_is_list($batch) || ! is_int($pages) || ! is_int($total)) {
                throw new \RuntimeException("Contabo: page {$page} has no \"data\" list or no pagination.");
            }

            foreach ($batch as $item) {
                if (! is_array($item) || ! isset($item['instanceId']) || ! is_scalar($item['instanceId'])) {
                    throw new \RuntimeException("Contabo: an item of page {$page} has no instanceId.");
                }
                $items[] = $item;
            }

            $page++;
        } while ($page <= $pages);

        // Something added or removed between two pages would also land here: the next pass is clean.
        if (count($items) !== $total) {
            throw new \RuntimeException('Contabo: '.count($items)." instances read, the API announces {$total}.");
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function page(string $token, int $page): array
    {
        $answer = Http::withToken($token)
            ->withHeaders(['x-request-id' => (string) Str::uuid()])
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->get(self::ENDPOINT.'/compute/instances', ['page' => $page, 'size' => self::PER_PAGE])
            ->throw()
            ->json();

        if (! is_array($answer)) {
            throw new \RuntimeException("Contabo: page {$page} is not a JSON object.");
        }

        return $answer;
    }

    /** @param  array<string, mixed>  $item */
    private function vps(array $item): DiscoveredResource
    {
        $id = (string) $item['instanceId'];

        return DiscoveredResource::fromArray([
            'external_id' => $id, 'type' => 'vps',
            'name' => ($item['displayName'] ?? null) ?: (($item['name'] ?? null) ?: $id),
            'status' => $item['status'] ?? null, 'region' => $item['region'] ?? null,
            'ipv4' => data_get($item, 'ipConfig.v4.ip'), 'ipv6' => data_get($item, 'ipConfig.v6.ip'),
            'specs' => [
                'product_id' => $item['productId'] ?? null,
                'cores' => $item['cpuCores'] ?? null,
                'ram_gb' => is_numeric($item['ramMb'] ?? null) ? round($item['ramMb'] / 1024, 1) : null,
                'disk_gb' => is_numeric($item['diskMb'] ?? null) ? round($item['diskMb'] / 1024, 1) : null,
            ],
            // Not exposed by the API.
            'monthly_cost' => null,
            'currency' => 'EUR', 'raw' => PickFields::from($item, self::RAW_INSTANCE),
        ]);
    }
}
