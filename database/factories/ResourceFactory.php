<?php

namespace Database\Factories;

use App\Models\Provider;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<\App\Models\Resource>
 */
class ResourceFactory extends Factory
{
    /**
     * Addresses come from the documentation range 192.0.2.0/24, hosts from example.com.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 99999);

        return [
            'provider_id' => Provider::factory(),
            'external_id' => "ext-{$number}",
            'type' => 'cloud_server',
            'name' => "vm-{$number}.example.com",
            'status' => 'running',
            'region' => 'region-1',
            'ipv4' => '192.0.2.'.($number % 254 + 1),
            'ipv6' => null,
            'specs' => ['cores' => 2, 'memory_gb' => 4],
            'monthly_cost' => null,
            'currency' => 'EUR',
            'raw' => null,
            'cost_source' => null,
            'cost_exemption' => null,
            'cost_observed_at' => null,
            'cost_period_end' => null,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'decommissioned_at' => null,
        ];
    }

    public function costing(string $amount, string $source = 'manual'): static
    {
        return $this->state([
            'monthly_cost' => $amount,
            'cost_source' => $source,
            'cost_observed_at' => now(),
        ]);
    }

    public function decommissioned(): static
    {
        return $this->state(['decommissioned_at' => now()]);
    }
}
