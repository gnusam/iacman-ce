<?php

namespace Database\Factories;

use App\Models\Provider;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Provider>
 */
class ProviderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 99999);

        return [
            'key' => "fake-cloud-{$number}",
            'kind' => 'fake_cloud',
            'label' => "Fake cloud {$number}",
            'account' => null,
            'billable' => true,
            'enabled' => true,
            'config' => null,
            'last_collected_at' => null,
        ];
    }

    public function disabled(): static
    {
        return $this->state(['enabled' => false]);
    }

    public function collectedAt(\DateTimeInterface $at): static
    {
        return $this->state(['last_collected_at' => $at]);
    }
}
