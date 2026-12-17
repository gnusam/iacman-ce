<?php

namespace Database\Factories;

use App\Models\Client;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Client>
 */
class ClientFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 99999);

        return [
            'source' => 'manual',
            'external_id' => "client-{$number}",
            'name' => "Example client {$number}",
            'active' => true,
            'email' => "contact-{$number}@example.com",
            'phone' => null,
            'address' => null,
            'zip' => null,
            'city' => null,
            'registration_number' => null,
            'last_synced_at' => null,
        ];
    }
}
