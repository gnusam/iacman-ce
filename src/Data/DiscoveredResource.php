<?php

namespace IacMan\Data;

use IacMan\Support\RawRedactor;

final readonly class DiscoveredResource
{
    /** Keys accepted by fromArray(), in the order of the constructor. */
    private const KEYS = [
        'external_id', 'type', 'name', 'status', 'region', 'ipv4', 'ipv6',
        'specs', 'monthly_cost', 'currency', 'cost_source', 'raw', 'hosted_on_server',
    ];

    /**
     * @param  array<string, mixed>  $specs  build through fromArray() so it goes through RawRedactor
     * @param  array<string, mixed>  $raw  fields picked from the provider payload; build through fromArray() so it goes through RawRedactor
     * @param  ?string  $hostedOnServer  name of the logical server that runs it; the sync looks it up by exact name and never creates a server
     */
    public function __construct(
        public string $externalId,
        public string $type,
        public string $name,
        public ?string $status = null,
        public ?string $region = null,
        public ?string $ipv4 = null,
        public ?string $ipv6 = null,
        public array $specs = [],
        public ?float $monthlyCost = null,
        public ?string $currency = null,
        public ?string $costSource = null,
        public array $raw = [],
        public ?string $hostedOnServer = null,
    ) {}

    /**
     * Builds a resource from the snake_case array contract; `specs` and `raw` go through RawRedactor.
     *
     * @param  array<string, mixed>  $item
     *
     * @throws \InvalidArgumentException on an unknown key or a missing external_id, type or name
     */
    public static function fromArray(array $item): self
    {
        $unknown = array_diff(array_keys($item), self::KEYS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown resource key: '.implode(', ', $unknown));
        }

        foreach (['external_id', 'type', 'name'] as $required) {
            if (! isset($item[$required]) || $item[$required] === '') {
                throw new \InvalidArgumentException("Missing resource key: {$required}");
            }
        }

        return new self(
            externalId: (string) $item['external_id'],
            type: (string) $item['type'],
            name: (string) $item['name'],
            status: $item['status'] ?? null,
            region: $item['region'] ?? null,
            ipv4: $item['ipv4'] ?? null,
            ipv6: $item['ipv6'] ?? null,
            specs: RawRedactor::redact($item['specs'] ?? []),
            monthlyCost: isset($item['monthly_cost']) ? (float) $item['monthly_cost'] : null,
            currency: $item['currency'] ?? null,
            costSource: $item['cost_source'] ?? null,
            raw: RawRedactor::redact($item['raw'] ?? []),
            hostedOnServer: ($item['hosted_on_server'] ?? null) === '' ? null : ($item['hosted_on_server'] ?? null),
        );
    }

    /**
     * snake_case attributes for Resource::fill(). `hostedOnServer` is not one of them: it is a
     * name, which the sync turns into `hosted_on_server_id`.
     *
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        return [
            'external_id' => $this->externalId,
            'type' => $this->type,
            'name' => $this->name,
            'status' => $this->status,
            'region' => $this->region,
            'ipv4' => $this->ipv4,
            'ipv6' => $this->ipv6,
            'specs' => $this->specs,
            'monthly_cost' => $this->monthlyCost,
            'currency' => $this->currency,
            'cost_source' => $this->costSource,
            'raw' => $this->raw,
        ];
    }
}
