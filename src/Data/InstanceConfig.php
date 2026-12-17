<?php

namespace IacMan\Data;

/**
 * The resolved configuration of one integration instance. It holds secrets, so it never
 * leaves the process: no serialization (cache, queue, database) and masked debug output.
 */
final readonly class InstanceConfig
{
    /**
     * @param  array<string, ?string>  $values  field name => value
     * @param  list<string>  $secretFields  names of the fields to mask
     */
    public function __construct(
        public string $integration,
        public string $name,
        private array $values,
        private array $secretFields,
    ) {}

    public function get(string $field): ?string
    {
        $value = $this->values[$field] ?? null;

        return $value === '' ? null : $value;
    }

    public function require(string $field): string
    {
        $value = $this->get($field);

        if ($value === null) {
            throw new \LogicException("Field {$field} of integration {$this->integration} instance {$this->name} is empty.");
        }

        return $value;
    }

    /** 'hetzner-cloud' for the default instance, 'gandi-2' for the instance named '2'. */
    public function providerKey(): string
    {
        $base = str_replace('_', '-', $this->integration);

        return $this->name === 'default' ? $base : "{$base}-{$this->name}";
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        $values = [];
        foreach ($this->values as $field => $value) {
            $values[$field] = in_array($field, $this->secretFields, true) && $value !== null && $value !== '' ? '***' : $value;
        }

        return ['integration' => $this->integration, 'name' => $this->name, 'values' => $values];
    }

    public function __serialize(): array
    {
        throw new \LogicException('InstanceConfig holds secrets and must never be serialized (cache, queue or database).');
    }
}
