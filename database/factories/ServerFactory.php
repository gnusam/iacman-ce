<?php

namespace Database\Factories;

use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Server>
 */
class ServerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 99999);

        return [
            'name' => "srv-{$number}",
            'hostname' => "srv-{$number}.example.com",
            'os' => null,
            'reverse_dns' => null,
            'service_type' => null,
            'ports_services' => null,
            'lifecycle' => 'active',
            'decommission_at' => null,
            'notes' => null,
        ];
    }
}
