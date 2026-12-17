<?php

namespace Tests\Feature;

use App\Models\Provider;
use App\Models\Resource;
use App\Models\Server;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LinkServersTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_active_machine_gets_a_server_named_after_it(): void
    {
        $provider = Provider::factory()->create();
        foreach (['cloud_server', 'vps', 'dedicated'] as $type) {
            Resource::factory()->for($provider)->create(['type' => $type, 'name' => "{$type}.example.com"]);
        }

        $output = $this->link();

        $this->assertSame(['cloud_server.example.com', 'dedicated.example.com', 'vps.example.com'], Server::orderBy('name')->pluck('name')->all());
        $this->assertSame(3, Server::whereColumn('name', 'hostname')->count());
        foreach (Resource::all() as $resource) {
            $this->assertSame([$resource->name], $resource->servers()->pluck('name')->all());
        }
        $this->assertStringContainsString('3 server(s) created, 3 machine(s) attached.', $output);
    }

    public function test_a_second_pass_changes_nothing(): void
    {
        Resource::factory()->count(2)->create();
        $this->link();
        $before = [Server::count(), DB::table('resource_server')->count(), Server::pluck('updated_at', 'id')->all()];

        $output = $this->link();

        $this->assertEquals($before, [Server::count(), DB::table('resource_server')->count(), Server::pluck('updated_at', 'id')->all()]);
        $this->assertStringContainsString('0 server(s) created, 0 machine(s) attached.', $output);
    }

    public function test_a_decommissioned_machine_creates_nothing(): void
    {
        Resource::factory()->decommissioned()->create();

        $this->link();

        $this->assertSame(0, Server::count());
    }

    public function test_a_resource_that_is_not_a_machine_creates_nothing(): void
    {
        foreach (['domain', 'volume', 'primary_ip', 'floating_ip', 'load_balancer', 'zone'] as $type) {
            Resource::factory()->create(['type' => $type]);
        }

        $this->link();

        $this->assertSame(0, Server::count());
    }

    public function test_an_existing_server_is_attached_and_never_modified(): void
    {
        $server = Server::factory()->create([
            'name' => 'edge.example.com', 'hostname' => 'typed.example.com', 'os' => 'Debian', 'notes' => 'typed by hand',
        ]);
        $machine = Resource::factory()->create(['name' => 'edge.example.com']);
        $updatedAt = $server->fresh()->updated_at;

        $this->link();

        $this->assertSame(1, Server::count());
        $this->assertSame([$server->id], $machine->servers()->pluck('servers.id')->all());
        $fresh = $server->fresh();
        $this->assertSame('typed.example.com', $fresh->hostname);
        $this->assertSame('Debian', $fresh->os);
        $this->assertSame('typed by hand', $fresh->notes);
        $this->assertEquals($updatedAt, $fresh->updated_at);
    }

    public function test_a_machine_already_linked_to_another_server_is_left_alone(): void
    {
        $chosen = Server::factory()->create(['name' => 'chosen']);
        $machine = Resource::factory()->create(['name' => 'other.example.com']);
        $machine->servers()->attach($chosen);

        $this->link();

        $this->assertSame(['chosen'], Server::pluck('name')->all());
        $this->assertSame(['chosen'], $machine->servers()->pluck('name')->all());
    }

    public function test_two_machines_with_the_same_name_share_one_server(): void
    {
        Resource::factory()->count(2)->create(['name' => 'twin.example.com']);

        $this->link();

        $this->assertSame(1, Server::count());
        $this->assertSame(2, Server::firstOrFail()->resources()->count());
    }

    private function link(): string
    {
        $status = Artisan::call('iacman:link-servers');
        $this->assertSame(0, $status);

        return Artisan::output();
    }
}
