<?php

namespace Tests\Feature;

use App\Models\Provider;
use App\Models\Resource;
use App\Models\Server;
use IacMan\Data\DiscoveredResource;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Fixtures\FakeCollectorIntegration;
use Tests\TestCase;

class CollectResourcesTest extends TestCase
{
    use RefreshDatabase;

    /** Stands for a secret: it must never reach the database or the output. */
    private const CANARY = 'canary-secret-value';

    /** @var list<string> */
    private array $variables = [];

    protected function setUp(): void
    {
        parent::setUp();

        FakeCollectorIntegration::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->variables as $name) {
            unset($_SERVER[$name]);
        }
        FakeCollectorIntegration::reset();
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_creates_one_provider_per_configured_instance_with_the_keys_of_the_env_protocol(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token', 'FAKECLOUD_INSTANCES' => 'default,second', 'FAKECLOUD_SECOND_TOKEN' => 'b-token']);

        $this->collect();

        $this->assertSame(['fake-cloud', 'fake-cloud-second'], Provider::orderBy('key')->pluck('key')->all());

        $provider = Provider::where('key', 'fake-cloud-second')->first();
        $this->assertSame('fake_cloud', $provider->kind);
        $this->assertSame('Fake cloud (second)', $provider->label);
        $this->assertSame('FAKECLOUD', $provider->account);
        $this->assertTrue($provider->billable);
        $this->assertTrue($provider->enabled);
        $this->assertSame(['instance' => 'second'], $provider->config);
        $this->assertSame('Fake cloud', Provider::where('key', 'fake-cloud')->value('label'));
    }

    public function test_the_billable_flag_comes_from_the_integration(): void
    {
        FakeCollectorIntegration::$billable = false;
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);

        $this->collect();

        $this->assertFalse(Provider::where('key', 'fake-cloud')->firstOrFail()->billable);
    }

    public function test_an_existing_provider_is_never_rewritten(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        $this->collect();

        Provider::where('key', 'fake-cloud')->update(['label' => 'Edited label', 'account' => 'edited', 'billable' => false]);
        $this->collect();

        $provider = Provider::where('key', 'fake-cloud')->firstOrFail();
        $this->assertSame('Edited label', $provider->label);
        $this->assertSame('edited', $provider->account);
        $this->assertFalse($provider->billable);
        $this->assertTrue($provider->enabled);
        $this->assertSame(1, Provider::count());
    }

    public function test_a_disabled_provider_is_neither_collected_nor_modified(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        Carbon::setTestNow('2026-03-01 10:00:00');
        $this->collect();
        Provider::where('key', 'fake-cloud')->update(['enabled' => false]);
        FakeCollectorIntegration::$calls = [];
        Carbon::setTestNow('2026-03-02 10:00:00');

        $output = $this->collect($status);

        $this->assertSame([], FakeCollectorIntegration::$calls);
        $this->assertSame(0, $status);
        $this->assertSame('2026-03-01 10:00:00', Provider::where('key', 'fake-cloud')->firstOrFail()->last_collected_at->toDateTimeString());
        $this->assertFalse(Provider::where('key', 'fake-cloud')->value('enabled'));
        $this->assertStringContainsString('fake-cloud: disabled, skipped.', $output);
    }

    public function test_a_provider_whose_instance_left_the_environment_is_neither_collected_nor_modified(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token', 'FAKECLOUD_INSTANCES' => 'default,gone', 'FAKECLOUD_GONE_TOKEN' => 'b-token']);
        FakeCollectorIntegration::$behaviour['fake-cloud-gone'] = fn () => [$this->discovered('old')];
        $this->collect();

        $before = Provider::where('key', 'fake-cloud-gone')->firstOrFail();
        $resourceBefore = Resource::where('external_id', 'old')->firstOrFail();

        $this->configure(['FAKECLOUD_INSTANCES' => 'default']);
        unset($_SERVER['FAKECLOUD_GONE_TOKEN']);
        FakeCollectorIntegration::$calls = [];
        Carbon::setTestNow(now()->addDay());
        $this->collect();

        $this->assertNotContains('fake-cloud-gone', FakeCollectorIntegration::$calls);
        $after = Provider::where('key', 'fake-cloud-gone')->firstOrFail();
        $this->assertEquals($before->last_collected_at, $after->last_collected_at);
        $this->assertEquals($before->updated_at, $after->updated_at);
        $this->assertEquals($resourceBefore->last_seen_at, Resource::where('external_id', 'old')->firstOrFail()->last_seen_at);
    }

    public function test_it_upserts_by_provider_and_external_id_and_dates_every_pass(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [
            $this->discovered('srv-1', ['status' => 'running', 'name' => 'one.example.com']),
            $this->discovered('srv-2'),
        ];

        Carbon::setTestNow('2026-03-01 10:00:00');
        $this->collect();
        $first = Resource::where('external_id', 'srv-1')->firstOrFail();

        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [
            $this->discovered('srv-1', ['status' => 'stopped', 'name' => 'renamed.example.com']),
        ];
        Carbon::setTestNow('2026-03-02 10:00:00');
        $this->collect();

        $this->assertSame(2, Resource::count());
        $second = $first->fresh();
        $this->assertSame('stopped', $second->status);
        $this->assertSame('renamed.example.com', $second->name);
        $this->assertSame('2026-03-01 10:00:00', $second->first_seen_at->toDateTimeString());
        $this->assertSame('2026-03-02 10:00:00', $second->last_seen_at->toDateTimeString());
        $this->assertSame('2026-03-02 10:00:00', Provider::where('key', 'fake-cloud')->firstOrFail()->last_collected_at->toDateTimeString());
        $this->assertSame('2026-03-01 10:00:00', Resource::where('external_id', 'srv-2')->firstOrFail()->last_seen_at->toDateTimeString(), 'a resource not returned is not touched');
    }

    public function test_the_same_external_id_under_two_providers_gives_two_resources(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token', 'FAKECLOUD_INSTANCES' => 'default,second', 'FAKECLOUD_SECOND_TOKEN' => 'b-token']);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [$this->discovered('same')];
        FakeCollectorIntegration::$behaviour['fake-cloud-second'] = fn () => [$this->discovered('same')];

        $this->collect();

        $this->assertSame(2, Resource::where('external_id', 'same')->count());
    }

    public function test_a_collector_exception_keeps_last_collected_at_and_moves_on_to_the_next_provider(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token', 'FAKECLOUD_INSTANCES' => 'default,second', 'FAKECLOUD_SECOND_TOKEN' => 'b-token']);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [$this->discovered('kept')];
        FakeCollectorIntegration::$behaviour['fake-cloud-second'] = fn () => [$this->discovered('other')];
        Carbon::setTestNow('2026-03-01 10:00:00');
        $this->collect();

        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => throw new \RuntimeException('HTTP 503 from the API');
        FakeCollectorIntegration::$behaviour['fake-cloud-second'] = fn () => [$this->discovered('other')];
        Carbon::setTestNow('2026-03-02 10:00:00');
        $output = $this->collect($status);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('fake-cloud: collection failed, nothing was stored: HTTP 503 from the API', $output);
        $this->assertSame('2026-03-01 10:00:00', Provider::where('key', 'fake-cloud')->firstOrFail()->last_collected_at->toDateTimeString());
        $this->assertSame('2026-03-01 10:00:00', Resource::where('external_id', 'kept')->firstOrFail()->last_seen_at->toDateTimeString());
        $this->assertSame('2026-03-02 10:00:00', Provider::where('key', 'fake-cloud-second')->firstOrFail()->last_collected_at->toDateTimeString());
    }

    public function test_a_database_error_half_way_stores_nothing_for_that_provider(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [
            $this->discovered('fine'),
            $this->discovered('too-long', ['name' => str_repeat('x', 300)]),
        ];

        $output = $this->collect($status);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('collection failed', $output);
        $this->assertSame(0, Resource::count());
        $this->assertNull(Provider::where('key', 'fake-cloud')->firstOrFail()->last_collected_at);
    }

    public function test_something_that_is_not_a_discovered_resource_fails_the_provider(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [['external_id' => 'raw-array']];

        $output = $this->collect($status);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('must return DiscoveredResource objects', $output);
        $this->assertSame(0, Resource::count());
    }

    public function test_an_error_message_never_quotes_the_secret_of_the_instance(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => self::CANARY]);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => throw new \RuntimeException('GET https://api.example.com/?token='.self::CANARY.' failed');

        $output = $this->collect($status);

        $this->assertSame(1, $status);
        $this->assertStringNotContainsString(self::CANARY, $output);
        $this->assertStringContainsString('token=***', $output);
    }

    public function test_a_failed_collection_is_logged_with_its_provider_and_never_with_the_secret(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => self::CANARY]);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => throw new \RuntimeException('GET https://api.example.com/?token='.self::CANARY.' failed');
        $logged = [];
        Log::spy();
        Log::shouldReceive('error')->andReturnUsing(function (string $message, array $context = []) use (&$logged): void {
            $logged[] = [$message, $context];
        });

        $this->collect($status);

        $this->assertSame(1, $status);
        $this->assertCount(1, $logged);
        $this->assertSame('fake-cloud', $logged[0][1]['provider']);
        $this->assertSame('GET https://api.example.com/?token=*** failed', $logged[0][1]['message']);
        $this->assertStringNotContainsString(self::CANARY, json_encode($logged));
    }

    public function test_a_null_cost_does_not_wipe_a_cost_whose_source_is_set(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        $provider = $this->providerAfterFirstPass();
        Resource::factory()->for($provider)->create([
            'external_id' => 'typed', 'monthly_cost' => '19.90', 'cost_source' => 'manual',
        ]);
        Resource::factory()->for($provider)->create([
            'external_id' => 'invoiced', 'monthly_cost' => '5.00', 'cost_source' => 'invoice',
        ]);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [
            $this->discovered('typed'),
            $this->discovered('invoiced', ['monthly_cost' => null, 'cost_source' => 'hetzner_api']),
        ];

        $this->collect();

        $typed = Resource::where('external_id', 'typed')->firstOrFail();
        $this->assertSame('19.90', $typed->monthly_cost);
        $this->assertSame('manual', $typed->cost_source);
        $invoiced = Resource::where('external_id', 'invoiced')->firstOrFail();
        $this->assertSame('5.00', $invoiced->monthly_cost);
        $this->assertSame('invoice', $invoiced->cost_source, 'the API does not claim the figure');
    }

    public function test_a_null_cost_stays_null_when_no_source_is_set_and_a_priced_api_sets_both(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        $provider = $this->providerAfterFirstPass();
        Resource::factory()->for($provider)->create(['external_id' => 'free']);
        Resource::factory()->for($provider)->create(['external_id' => 'priced', 'monthly_cost' => '1.00', 'cost_source' => 'hetzner_api']);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [
            $this->discovered('free'),
            $this->discovered('priced', ['monthly_cost' => 7.5, 'cost_source' => 'hetzner_api']),
            $this->discovered('brand-new', ['monthly_cost' => 3, 'cost_source' => 'hetzner_api']),
        ];

        $this->collect();

        $this->assertNull(Resource::where('external_id', 'free')->firstOrFail()->monthly_cost);
        $this->assertSame('7.50', Resource::where('external_id', 'priced')->firstOrFail()->monthly_cost);
        $this->assertSame('3.00', Resource::where('external_id', 'brand-new')->firstOrFail()->monthly_cost);
        $this->assertSame('hetzner_api', Resource::where('external_id', 'brand-new')->firstOrFail()->cost_source);
    }

    public function test_the_collector_never_touches_what_only_a_person_sets(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        $provider = $this->providerAfterFirstPass();
        Resource::factory()->for($provider)->create([
            'external_id' => 'srv', 'cost_exemption' => 'internal', 'cost_period_end' => '2027-01-31',
        ]);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [$this->discovered('srv')];

        $this->collect();

        $resource = Resource::where('external_id', 'srv')->firstOrFail();
        $this->assertSame('internal', $resource->cost_exemption);
        $this->assertSame('2027-01-31', $resource->cost_period_end->toDateString());
    }

    public function test_no_currency_from_the_api_gives_the_default_and_keeps_an_existing_one(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        $provider = $this->providerAfterFirstPass();
        Resource::factory()->for($provider)->create(['external_id' => 'usd', 'currency' => 'USD']);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [$this->discovered('usd'), $this->discovered('new')];

        $this->collect();

        $this->assertSame('USD', Resource::where('external_id', 'usd')->firstOrFail()->currency);
        $this->assertSame('EUR', Resource::where('external_id', 'new')->firstOrFail()->currency);
    }

    public function test_resource_filters_apply_before_the_upsert(): void
    {
        FakeCollectorIntegration::$filter = fn (DiscoveredResource $resource, Provider $provider): bool => ! str_starts_with($resource->name, 'private-') && $provider->kind === 'fake_cloud';
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [
            $this->discovered('keep', ['name' => 'public.example.com']),
            $this->discovered('drop', ['name' => 'private-box.example.com']),
        ];

        $output = $this->collect();

        $this->assertSame(['keep'], Resource::pluck('external_id')->all());
        $this->assertStringContainsString('1 resource(s) collected', $output);
    }

    public function test_a_resource_seen_again_loses_its_decommissioned_date(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        $provider = $this->providerAfterFirstPass();
        Resource::factory()->for($provider)->decommissioned()->create(['external_id' => 'back']);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [$this->discovered('back')];

        $this->collect();

        $this->assertNull(Resource::where('external_id', 'back')->firstOrFail()->decommissioned_at);
    }

    public function test_a_named_server_is_resolved_by_exact_name_and_never_created(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        $web = Server::factory()->create(['name' => 'web-1']);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [
            $this->discovered('known', ['hosted_on_server' => 'web-1']),
            $this->discovered('unknown', ['hosted_on_server' => 'db-9']),
            $this->discovered('other-case', ['hosted_on_server' => 'WEB-1']),
            $this->discovered('unnamed'),
            new DiscoveredResource('direct', 'hosted_app', 'direct.example.com', hostedOnServer: 'web-1'),
        ];

        $this->collect();

        $this->assertSame($web->id, Resource::where('external_id', 'known')->firstOrFail()->hosted_on_server_id);
        $this->assertSame($web->id, Resource::where('external_id', 'direct')->firstOrFail()->hosted_on_server_id);
        $this->assertNull(Resource::where('external_id', 'unknown')->firstOrFail()->hosted_on_server_id);
        $this->assertNull(Resource::where('external_id', 'other-case')->firstOrFail()->hosted_on_server_id);
        $this->assertNull(Resource::where('external_id', 'unnamed')->firstOrFail()->hosted_on_server_id);
        $this->assertSame(['web-1'], Server::pluck('name')->all(), 'no server is created from a name');
    }

    public function test_the_link_to_the_server_follows_every_pass(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        $first = Server::factory()->create(['name' => 'web-1']);
        $second = Server::factory()->create(['name' => 'web-2']);
        $behaviour = fn (?string $name) => fn () => [$this->discovered('app', ['hosted_on_server' => $name])];

        FakeCollectorIntegration::$behaviour['fake-cloud'] = $behaviour('web-1');
        $this->collect();
        $this->assertSame($first->id, Resource::where('external_id', 'app')->firstOrFail()->hosted_on_server_id);

        FakeCollectorIntegration::$behaviour['fake-cloud'] = $behaviour('web-2');
        $this->collect();
        $this->assertSame($second->id, Resource::where('external_id', 'app')->firstOrFail()->hosted_on_server_id, 'moved');

        FakeCollectorIntegration::$behaviour['fake-cloud'] = $behaviour('retired');
        $this->collect();
        $this->assertNull(Resource::where('external_id', 'app')->firstOrFail()->hosted_on_server_id, 'the name is no longer known');

        // A server typed in after the first passes is picked up by the next one.
        $late = Server::factory()->create(['name' => 'retired']);
        $this->collect();
        $this->assertSame($late->id, Resource::where('external_id', 'app')->firstOrFail()->hosted_on_server_id);
    }

    public function test_a_collector_that_names_no_server_leaves_a_link_set_by_hand(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        $server = Server::factory()->create();
        $provider = $this->providerAfterFirstPass();
        Resource::factory()->for($provider)->create(['external_id' => 'manual-link', 'hosted_on_server_id' => $server->id]);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [$this->discovered('manual-link')];

        $this->collect();

        $this->assertSame($server->id, Resource::where('external_id', 'manual-link')->firstOrFail()->hosted_on_server_id);
    }

    public function test_no_secret_reaches_the_database_through_raw(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => self::CANARY]);
        $payload = [
            'id' => 12,
            'labels' => ['team' => 'blue'],
            'env' => 'DB_PASSWORD='.self::CANARY,
            'user_data' => '#cloud-config password: '.self::CANARY,
            'protection' => ['delete' => false, 'api_token' => self::CANARY],
            'nested' => ['deeper' => ['environment' => ['SECRET_KEY' => self::CANARY], 'region' => 'r1']],
            'list' => [['name' => 'one', 'private_key' => self::CANARY]],
            // Under names that tell nothing.
            'settings' => [['key' => 'DB_PASSWORD', 'value' => self::CANARY]],
            'composeFile' => "services:\n  web:\n    environment:\n      - DB_PASSWORD=".self::CANARY,
            'repository' => 'https://'.self::CANARY.'@git.example.com/app.git',
            'object' => (object) ['payload' => json_encode(['password' => self::CANARY])],
        ];
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [
            // Through fromArray(), which redacts.
            $this->discovered('via-from-array', ['raw' => $payload]),
            // Through the constructor, which does not: the sync redacts again.
            new DiscoveredResource('via-constructor', 'cloud_server', 'direct.example.com', raw: $payload),
        ];

        $output = $this->collect($status);

        $this->assertSame(0, $status);
        $this->assertSame(2, Resource::count());
        $this->assertStringNotContainsString(self::CANARY, $output);

        // Everything that was written, in every table that may hold collected data.
        $stored = json_encode([
            DB::table('resources')->get(),
            DB::table('providers')->get(),
            DB::table('servers')->get(),
            DB::table('clients')->get(),
        ]);
        $this->assertStringNotContainsString(self::CANARY, $stored);

        $raw = Resource::where('external_id', 'via-constructor')->firstOrFail()->raw;
        $this->assertSame(12, $raw['id'], 'harmless data is kept');
        $this->assertSame(['team' => 'blue'], $raw['labels']);
        $this->assertSame('r1', $raw['nested']['deeper']['region']);
        $this->assertArrayNotHasKey('env', $raw);
        $this->assertArrayNotHasKey('user_data', $raw);
        $this->assertArrayNotHasKey('environment', $raw['nested']['deeper']);
        $this->assertArrayNotHasKey('api_token', $raw['protection']);
    }

    public function test_no_secret_reaches_the_database_through_specs(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => self::CANARY]);
        $specs = [
            'cores' => 4,
            'region' => 'r1',
            'root_password' => self::CANARY,
            'nested' => ['env' => ['DB_PASSWORD' => self::CANARY], 'ram_gb' => 8],
            'settings' => [['key' => 'DB_PASSWORD', 'value' => self::CANARY]],
        ];
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [
            $this->discovered('via-from-array', ['specs' => $specs]),
            new DiscoveredResource('via-constructor', 'cloud_server', 'direct.example.com', specs: $specs),
        ];

        $this->collect($status);

        $this->assertSame(0, $status);
        $this->assertStringNotContainsString(self::CANARY, json_encode(DB::table('resources')->get()));

        foreach (['via-from-array', 'via-constructor'] as $externalId) {
            $stored = Resource::where('external_id', $externalId)->firstOrFail()->specs;
            $this->assertSame(4, $stored['cores'], 'harmless data is kept');
            $this->assertSame(8, $stored['nested']['ram_gb']);
            $this->assertArrayNotHasKey('root_password', $stored);
            $this->assertArrayNotHasKey('env', $stored['nested']);
        }
    }

    public function test_an_oversized_raw_is_truncated_before_the_database(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => [
            new DiscoveredResource('big', 'cloud_server', 'big.example.com', raw: ['blob' => str_repeat('a', 200000), 'small' => 1]),
        ];

        $this->collect();

        $this->assertLessThan(70000, strlen((string) DB::table('resources')->value('raw')));
    }

    public function test_the_provider_argument_restricts_the_pass_and_an_unknown_key_fails(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token', 'FAKECLOUD_INSTANCES' => 'default,second', 'FAKECLOUD_SECOND_TOKEN' => 'b-token']);

        $this->collect($status, 'fake-cloud-second');
        $this->assertSame(0, $status);
        $this->assertSame(['fake-cloud-second'], FakeCollectorIntegration::$calls);

        $output = $this->collect($status, 'nope');
        $this->assertSame(1, $status);
        $this->assertStringContainsString('No configured provider has the key nope.', $output);
    }

    public function test_without_any_configured_instance_nothing_is_created(): void
    {
        $this->install();

        $output = $this->collect($status);

        $this->assertSame(0, $status);
        $this->assertSame(0, Provider::count());
        $this->assertSame([], FakeCollectorIntegration::$calls);
        $this->assertStringContainsString('No enabled provider to collect.', $output);
    }

    public function test_the_report_follows_the_application_language(): void
    {
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);

        app()->setLocale('es');
        $this->assertStringContainsString('fake-cloud: 0 recurso(s) recopilado(s).', $this->collect());

        app()->setLocale('fr');
        $this->assertStringContainsString('fake-cloud : 0 ressource(s) collect', $this->collect());
    }

    private function providerAfterFirstPass(): Provider
    {
        $this->collect();

        return Provider::where('key', 'fake-cloud')->firstOrFail();
    }

    /** @param  array<string, mixed>  $overrides */
    private function discovered(string $externalId, array $overrides = []): DiscoveredResource
    {
        return DiscoveredResource::fromArray([
            'external_id' => $externalId,
            'type' => 'cloud_server',
            'name' => "{$externalId}.example.com",
            'ipv4' => '192.0.2.10',
            ...$overrides,
        ]);
    }

    private function install(): void
    {
        $this->app->tag([FakeCollectorIntegration::class], IntegrationRegistry::TAG);
        $this->app->forgetInstance(IntegrationRegistry::class);
    }

    /** @param  array<string, string>  $variables */
    private function configure(array $variables): void
    {
        foreach ($variables as $name => $value) {
            $this->variables[] = $name;
            $_SERVER[$name] = $value;
        }

        $this->install();
    }

    private function collect(?int &$status = null, ?string $provider = null): string
    {
        $this->app->forgetInstance(IntegrationRegistry::class);
        $status = Artisan::call('iacman:collect', $provider === null ? [] : ['provider' => $provider]);

        return Artisan::output();
    }
}
