<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Provider;
use App\Models\Resource;
use App\Models\Server;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Freezes the baseline schema: the exact columns of every table, the unique indexes the
 * upserts rely on, and the column types an existing installation already has.
 */
class BaselineSchemaTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, list<string>}> */
    public static function tables(): array
    {
        return [
            'providers' => ['providers', [
                'id', 'key', 'kind', 'label', 'account', 'billable', 'enabled', 'config',
                'last_collected_at', 'created_at', 'updated_at',
            ]],
            'resources' => ['resources', [
                'id', 'provider_id', 'hosted_on_server_id', 'external_id', 'type', 'name', 'status', 'region',
                'ipv4', 'ipv6', 'specs', 'monthly_cost', 'currency', 'raw', 'cost_source', 'cost_exemption',
                'cost_observed_at', 'cost_period_end', 'first_seen_at', 'last_seen_at', 'decommissioned_at',
                'created_at', 'updated_at',
            ]],
            'servers' => ['servers', [
                'id', 'name', 'hostname', 'os', 'reverse_dns', 'service_type', 'ports_services', 'lifecycle',
                'decommission_at', 'notes', 'created_at', 'updated_at',
            ]],
            'clients' => ['clients', [
                'id', 'source', 'external_id', 'name', 'active', 'email', 'phone', 'address', 'zip', 'city',
                'registration_number', 'last_synced_at', 'created_at', 'updated_at',
            ]],
            'resource_server' => ['resource_server', ['resource_id', 'server_id']],
            'client_resource' => ['client_resource', ['resource_id', 'client_id']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('tables')]
    public function test_each_table_has_exactly_the_baseline_columns(string $table, array $expected): void
    {
        $columns = array_column(Schema::getColumns($table), 'name');

        $this->assertEqualsCanonicalizing($expected, $columns);
    }

    public function test_no_other_application_table_exists(): void
    {
        $framework = ['users', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations'];
        $owned = array_merge($framework, array_keys(self::tables()));

        $found = array_column(Schema::getTables(), 'name');

        $this->assertSame([], array_values(array_diff($found, $owned)));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function uniqueIndexes(): array
    {
        return [
            'providers.key' => ['providers', ['key']],
            'resources.provider_id + external_id' => ['resources', ['provider_id', 'external_id']],
            'clients.source + external_id' => ['clients', ['source', 'external_id']],
            // An existing installation has it, and iacman:link-servers looks a server up by name.
            'servers.name' => ['servers', ['name']],
        ];
    }

    /** @param list<string> $columns */
    #[DataProvider('uniqueIndexes')]
    public function test_the_unique_indexes_exist(string $table, array $columns): void
    {
        $found = collect(Schema::getIndexes($table))
            ->filter(fn (array $index): bool => $index['unique'] && ! $index['primary'])
            ->map(fn (array $index): array => $index['columns'])
            ->all();

        $this->assertContains($columns, $found);
    }

    public function test_the_pivots_are_keyed_on_both_columns(): void
    {
        foreach (['resource_server', 'client_resource'] as $table) {
            $primary = collect(Schema::getIndexes($table))->firstWhere('primary', true);

            $this->assertNotNull($primary, $table);
            $this->assertEqualsCanonicalizing(array_column(Schema::getColumns($table), 'name'), $primary['columns']);
        }
    }

    public function test_json_columns_are_jsonb_and_money_keeps_its_precision(): void
    {
        $types = fn (string $table): array => collect(Schema::getColumns($table))->pluck('type_name', 'name')->all();

        $this->assertSame('jsonb', $types('providers')['config']);
        $this->assertSame('jsonb', $types('resources')['specs']);
        $this->assertSame('jsonb', $types('resources')['raw']);

        $cost = collect(Schema::getColumns('resources'))->firstWhere('name', 'monthly_cost');
        $this->assertSame('numeric(10,2)', $cost['type']);

        $currency = collect(Schema::getColumns('resources'))->firstWhere('name', 'currency');
        $this->assertSame('character varying(3)', $currency['type']);
        $this->assertStringContainsString("'EUR'", $currency['default']);
    }

    public function test_the_defaults_and_nullability_match_production(): void
    {
        $column = fn (string $table, string $name): array => collect(Schema::getColumns($table))->firstWhere('name', $name);

        $this->assertSame('true', $column('providers', 'billable')['default']);
        $this->assertSame('true', $column('providers', 'enabled')['default']);
        $this->assertSame('true', $column('clients', 'active')['default']);
        $this->assertStringContainsString("'active'", $column('servers', 'lifecycle')['default']);

        $this->assertFalse($column('resources', 'provider_id')['nullable']);
        $this->assertFalse($column('resources', 'external_id')['nullable']);
        $this->assertTrue($column('resources', 'name')['nullable']);
        $this->assertTrue($column('resources', 'hosted_on_server_id')['nullable']);
        $this->assertFalse($column('servers', 'name')['nullable']);
        $this->assertFalse($column('clients', 'external_id')['nullable']);
        $this->assertFalse($column('clients', 'source')['nullable']);
    }

    public function test_postgres_jit_is_off_for_the_database(): void
    {
        $this->assertSame('off', DB::scalar('show jit'));
    }

    public function test_the_unique_indexes_refuse_a_duplicate(): void
    {
        $provider = Provider::factory()->create();
        Resource::factory()->for($provider)->create(['external_id' => 'same']);

        try {
            Resource::factory()->for($provider)->create(['external_id' => 'same']);
            $this->fail('A second resource with the same provider and external id was accepted.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_relations_and_casts_work_on_a_resource(): void
    {
        $server = Server::factory()->create();
        $client = Client::factory()->create();
        $resource = Resource::factory()->costing('12.5')->create([
            'hosted_on_server_id' => $server->id,
            'specs' => ['cores' => 4],
        ]);
        $resource->servers()->attach($server);
        $resource->clients()->attach($client);

        $resource = $resource->fresh();

        $this->assertSame('12.50', $resource->monthly_cost);
        $this->assertSame(['cores' => 4], $resource->specs);
        $this->assertTrue($resource->hostedOnServer->is($server));
        $this->assertTrue($resource->servers->first()->is($server));
        $this->assertTrue($resource->clients->first()->is($client));
        $this->assertTrue($resource->provider->resources->first()->is($resource));
        $this->assertTrue($server->resources->first()->is($resource));
        $this->assertTrue($client->resources->first()->is($resource));
    }

    public function test_deleting_a_provider_deletes_its_resources_and_a_server_only_unlinks(): void
    {
        $server = Server::factory()->create();
        $resource = Resource::factory()->create(['hosted_on_server_id' => $server->id]);

        $server->delete();
        $this->assertNull($resource->fresh()->hosted_on_server_id);

        $resource->provider->delete();
        $this->assertNull(Resource::find($resource->id));
    }

    public function test_migrate_fresh_passes_and_rolls_back(): void
    {
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $this->assertTrue(Schema::hasTable('resources'));

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--force' => true, '--step' => 100]));
        $this->assertFalse(Schema::hasTable('resources'));
        $this->assertFalse(Schema::hasTable('providers'));

        // Leave the schema the way RefreshDatabase expects it.
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }
}
