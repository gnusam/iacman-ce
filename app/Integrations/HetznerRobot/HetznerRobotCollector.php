<?php

namespace App\Integrations\HetznerRobot;

use IacMan\Contracts\Collector;
use IacMan\Data\DiscoveredResource;
use IacMan\Data\InstanceConfig;
use IacMan\Support\PickFields;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Hetzner Robot: dedicated servers, additional IPs and Storage Boxes of one account.
 *
 * Robot is a different API from Hetzner Cloud: another host, Basic authentication with a web
 * service user created in the Robot console, and a list whose every element is wrapped under
 * a key named after its type (`[{"server": {...}}]`). It exposes no price: the monthly cost
 * stays empty and is typed by hand or read from invoices.
 *
 * Every list is read whole or the pass fails: the caller concludes that a resource is gone from
 * an answer that does not have it.
 */
final class HetznerRobotCollector implements Collector
{
    private const ENDPOINT = 'https://robot-ws.your-server.de';

    private const TIMEOUT_SECONDS = 30;

    /**
     * Robot answers 404 on an empty collection instead of an empty list, with a code that is
     * specific to each endpoint. Any other 404 is an error.
     */
    private const EMPTY_CODES = [
        '/server' => 'SERVER_NOT_FOUND',
        '/ip' => 'NOT_FOUND',
        '/storagebox' => 'STORAGEBOX_NOT_FOUND',
    ];

    /** Fields that `raw` keeps, per type: inventory data only, never the login of a Storage Box. */
    private const RAW_SERVER = [
        'server_number', 'server_name', 'server_ip', 'server_ipv6_net', 'product', 'dc', 'traffic', 'status',
        'cancelled', 'paid_until', 'ip', 'subnet.*.ip', 'subnet.*.mask',
    ];

    private const RAW_IP = ['ip', 'server_ip', 'server_number', 'locked'];

    private const RAW_STORAGE_BOX = ['id', 'name', 'product', 'cancelled', 'locked', 'location', 'linked_server', 'paid_until'];

    public function __construct(private readonly InstanceConfig $instance) {}

    public function discover(): array
    {
        return [
            ...array_map(fn (array $item) => $this->dedicatedServer($item), $this->unwrap('/server', 'server')),
            ...array_map(fn (array $item) => $this->additionalIp($item), $this->additionalIps()),
            ...array_map(fn (array $item) => $this->storageBox($item), $this->unwrap('/storagebox', 'storagebox')),
        ];
    }

    /**
     * Additional IPs only. `/ip` returns every IP, the main one of each server included, and
     * that one is already carried by the server resource (`ipv4`): a resource of its own would
     * be a duplicate. An IP equal to the IP of its server is the main one.
     *
     * @return list<array<string, mixed>>
     */
    private function additionalIps(): array
    {
        return array_values(array_filter(
            $this->unwrap('/ip', 'ip'),
            static fn (array $ip): bool => ($ip['ip'] ?? null) !== ($ip['server_ip'] ?? null),
        ));
    }

    /**
     * Robot wraps each element: `[{"server": {...}}, ...]`. An element that is not is an
     * answer that cannot be trusted, not an element to skip.
     *
     * @return list<array<string, mixed>>
     */
    private function unwrap(string $path, string $key): array
    {
        $rows = $this->get($path);
        $items = [];

        foreach ($rows as $row) {
            if (! is_array($row) || ! is_array($row[$key] ?? null)) {
                throw new \RuntimeException("Hetzner Robot {$path}: an element is not wrapped under \"{$key}\".");
            }
            $items[] = $row[$key];
        }

        return $items;
    }

    /** @return list<mixed> */
    private function get(string $path): array
    {
        $response = Http::withBasicAuth($this->instance->require('USER'), $this->instance->require('PASSWORD'))
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->get(self::ENDPOINT.$path);

        if ($this->isEmptyCollection($response, $path)) {
            return [];
        }

        $answer = $response->throw()->json();

        if (! is_array($answer) || ! array_is_list($answer)) {
            throw new \RuntimeException("Hetzner Robot {$path}: the answer is not a JSON list.");
        }

        return $answer;
    }

    private function isEmptyCollection(Response $response, string $path): bool
    {
        return $response->status() === 404 && $response->json('error.code') === self::EMPTY_CODES[$path];
    }

    /** @param  array<string, mixed>  $item */
    private function dedicatedServer(array $item): DiscoveredResource
    {
        $number = $item['server_number'] ?? $item['server_ip'] ?? null;
        if ($number === null) {
            throw new \RuntimeException('Hetzner Robot /server: a server has neither a number nor an IP.');
        }

        return DiscoveredResource::fromArray([
            // A stable id, "robot:<number>": a dedicated server typed in by hand with it is
            // updated by the collection, not duplicated.
            'external_id' => 'robot:'.$number,
            'type' => 'dedicated',
            // The name is free in Robot and often empty: the IP is the reliable mark.
            'name' => filled($item['server_name'] ?? null) ? $item['server_name'] : ($item['server_ip'] ?? null),
            'status' => $item['status'] ?? null,
            'region' => $item['dc'] ?? null,
            'ipv4' => $item['server_ip'] ?? null,
            'ipv6' => $item['server_ipv6_net'] ?? null,
            'specs' => $this->present([
                'product' => $item['product'] ?? null,
                'traffic' => $item['traffic'] ?? null,
                'paid_until' => $item['paid_until'] ?? null,
                'cancelled' => $item['cancelled'] ?? null,
            ]),
            'monthly_cost' => null,
            'currency' => 'EUR',
            'raw' => PickFields::from($item, self::RAW_SERVER),
        ]);
    }

    /** @param  array<string, mixed>  $item */
    private function additionalIp(array $item): DiscoveredResource
    {
        if (! filled($item['ip'] ?? null)) {
            throw new \RuntimeException('Hetzner Robot /ip: an element has no address.');
        }

        return DiscoveredResource::fromArray([
            'external_id' => 'robot-ip:'.$item['ip'],
            'type' => 'primary_ip',
            'name' => $item['ip'] ?? null,
            'ipv4' => $item['ip'] ?? null,
            'specs' => $this->present([
                // Ties the IP to the dedicated server that carries it, which is what lets an
                // additional IP be re-invoiced to the right customer.
                'server_ip' => $item['server_ip'] ?? null,
                'server_number' => $item['server_number'] ?? null,
                'locked' => $item['locked'] ?? null,
            ]),
            'monthly_cost' => null,
            'currency' => 'EUR',
            'raw' => PickFields::from($item, self::RAW_IP),
        ]);
    }

    /** @param  array<string, mixed>  $item */
    private function storageBox(array $item): DiscoveredResource
    {
        if (! isset($item['id'])) {
            throw new \RuntimeException('Hetzner Robot /storagebox: an element has no id.');
        }

        return DiscoveredResource::fromArray([
            'external_id' => 'robot-sb:'.$item['id'],
            'type' => 'object_storage',
            'name' => filled($item['name'] ?? null) ? $item['name'] : ($item['login'] ?? null),
            'region' => $item['location'] ?? null,
            'specs' => $this->present([
                'product' => $item['product'] ?? null,
                'quota_gb' => $item['disk_quota'] ?? null,
                'paid_until' => $item['paid_until'] ?? null,
            ]),
            'monthly_cost' => null,
            'currency' => 'EUR',
            'raw' => PickFields::from($item, self::RAW_STORAGE_BOX),
        ]);
    }

    /**
     * @param  array<string, mixed>  $specs
     * @return array<string, mixed>
     */
    private function present(array $specs): array
    {
        return array_filter($specs, static fn ($value): bool => $value !== null);
    }
}
