<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Resource;
use IacMan\Data\DiscoveredClient;
use IacMan\Support\EnvInstanceResolver;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Tests\Fixtures\ClientSourcesIntegration;
use Tests\Fixtures\ClosureClientSource;
use Tests\TestCase;

class SyncClientsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        unset($_SERVER['CLIENTSRC_TOKEN']);
        ClientSourcesIntegration::$sources = [];

        parent::tearDown();
    }

    public function test_without_a_source_nothing_is_written_and_the_exit_code_is_zero(): void
    {
        $manual = Client::factory()->create();

        [$code, $output] = $this->sync();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('No client source declared.', $output);
        $this->assertSame(1, Client::count());
        $this->assertTrue($manual->is(Client::first()));
    }

    public function test_the_clients_of_a_source_are_created_then_updated_by_source_and_identifier(): void
    {
        $this->declare(new ClosureClientSource('crm', fn () => [
            new DiscoveredClient('c1', 'Acme', email: 'acme@example.com', city: 'Springfield', registrationNumber: '123'),
            new DiscoveredClient('c2', 'Globex'),
        ]));

        [$code, $output] = $this->sync();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('crm: 2 client(s) synchronised, 0 deactivated.', $output);
        $acme = Client::where(['source' => 'crm', 'external_id' => 'c1'])->firstOrFail();
        $this->assertSame(['Acme', 'acme@example.com', 'Springfield', '123', true], [$acme->name, $acme->email, $acme->city, $acme->registration_number, $acme->active]);
        $this->assertNotNull($acme->last_synced_at);

        ClientSourcesIntegration::$sources = [];
        $this->declare(new ClosureClientSource('crm', fn () => [
            new DiscoveredClient('c1', 'Acme Corp', email: null, city: 'Shelbyville'),
            new DiscoveredClient('c2', 'Globex'),
        ]));

        $this->sync();

        $this->assertSame(2, Client::count());
        $acme->refresh();
        $this->assertSame(['Acme Corp', null, 'Shelbyville', null], [$acme->name, $acme->email, $acme->city, $acme->registration_number]);
    }

    public function test_a_client_typed_by_hand_is_never_touched_even_with_the_same_identifier(): void
    {
        $manual = Client::factory()->create(['external_id' => 'c1', 'name' => 'Typed by hand', 'email' => 'hand@example.com']);
        $this->declare(new ClosureClientSource('crm', fn () => [new DiscoveredClient('c1', 'From the source')]));

        $this->sync();

        $manual->refresh();
        $this->assertSame(['manual', 'Typed by hand', 'hand@example.com', true], [$manual->source, $manual->name, $manual->email, $manual->active]);
        $this->assertNull($manual->last_synced_at);
        $this->assertSame(2, Client::count());
    }

    public function test_a_client_the_source_no_longer_returns_is_deactivated_not_deleted(): void
    {
        $resource = Resource::factory()->create();
        $gone = Client::factory()->create(['source' => 'crm', 'external_id' => 'gone']);
        $gone->resources()->attach($resource);
        $kept = Client::factory()->create(['source' => 'crm', 'external_id' => 'kept']);
        $otherSource = Client::factory()->create(['source' => 'erp', 'external_id' => 'gone']);
        $manual = Client::factory()->create();
        $this->declare(new ClosureClientSource('crm', fn () => [new DiscoveredClient('kept', 'Kept')]));

        [, $output] = $this->sync();

        $this->assertStringContainsString('crm: 1 client(s) synchronised, 1 deactivated.', $output);
        $this->assertFalse($gone->refresh()->active);
        $this->assertSame([$resource->getKey()], $gone->resources()->pluck('resources.id')->all());
        $this->assertTrue($kept->refresh()->active);
        $this->assertTrue($otherSource->refresh()->active);
        $this->assertTrue($manual->refresh()->active);
    }

    public function test_a_client_that_comes_back_is_active_again(): void
    {
        $client = Client::factory()->create(['source' => 'crm', 'external_id' => 'c1', 'active' => false]);
        $this->declare(new ClosureClientSource('crm', fn () => [new DiscoveredClient('c1', 'Back')]));

        $this->sync();

        $this->assertTrue($client->refresh()->active);
    }

    public function test_a_source_reporting_a_client_as_inactive_is_believed(): void
    {
        $this->declare(new ClosureClientSource('crm', fn () => [new DiscoveredClient('c1', 'Closed', active: false)]));

        $this->sync();

        $this->assertFalse(Client::where('external_id', 'c1')->firstOrFail()->active);
    }

    public function test_the_failure_of_a_source_does_not_stop_the_others_and_sets_the_exit_code(): void
    {
        $_SERVER['CLIENTSRC_TOKEN'] = 'secret-token-value';
        $stays = Client::factory()->create(['source' => 'broken', 'external_id' => 'c1']);
        $this->declare(
            new ClosureClientSource('broken', function (): iterable {
                yield new DiscoveredClient('other', 'Listed before the failure');

                throw new \RuntimeException('401 for secret-token-value');
            }),
            new ClosureClientSource('crm', fn () => [new DiscoveredClient('c1', 'Acme')]),
        );

        [$code, $output] = $this->sync();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('broken: synchronisation failed, nothing was stored: 401 for ***', $output);
        $this->assertStringNotContainsString('secret-token-value', $output);
        $this->assertStringContainsString('crm: 1 client(s) synchronised', $output);
        $this->assertTrue(Client::where(['source' => 'crm', 'external_id' => 'c1'])->exists());
        $this->assertFalse(Client::where('external_id', 'other')->exists());
        $this->assertTrue($stays->refresh()->active, 'a failing source deactivates nothing');
    }

    public function test_a_failed_source_is_logged_with_its_key_and_never_with_the_secret(): void
    {
        $_SERVER['CLIENTSRC_TOKEN'] = 'secret-token-value';
        $this->declare(new ClosureClientSource('broken', fn () => throw new \RuntimeException('401 for secret-token-value')));
        $logged = [];
        Log::spy();
        Log::shouldReceive('error')->andReturnUsing(function (string $message, array $context = []) use (&$logged): void {
            $logged[] = [$message, $context];
        });

        [$code] = $this->sync();

        $this->assertSame(1, $code);
        $this->assertCount(1, $logged);
        $this->assertSame('broken', $logged[0][1]['source']);
        $this->assertSame('401 for ***', $logged[0][1]['message']);
        $this->assertStringNotContainsString('secret-token-value', json_encode($logged));
    }

    public function test_a_source_can_be_named_and_an_unknown_one_fails(): void
    {
        $this->declare(
            new ClosureClientSource('crm', fn () => [new DiscoveredClient('c1', 'Acme')]),
            new ClosureClientSource('erp', fn () => [new DiscoveredClient('e1', 'Initech')]),
        );

        [$code] = $this->sync('erp');
        $this->assertSame(0, $code);
        $this->assertSame(['erp'], Client::pluck('source')->all());

        [$code, $output] = $this->sync('nope');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('No declared client source has the key nope.', $output);
    }

    public function test_a_client_without_an_identifier_fails_the_source_and_stores_nothing(): void
    {
        $this->declare(new ClosureClientSource('crm', fn () => [new DiscoveredClient('c1', 'Acme'), new DiscoveredClient(' ', 'No id')]));

        [$code, $output] = $this->sync();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('A client without an identifier was returned.', $output);
        $this->assertSame(0, Client::count());
    }

    public function test_the_manual_key_is_refused_to_a_source(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('reserved');

        $this->declare(new ClosureClientSource('manual', fn () => []));

        $this->app->make(IntegrationRegistry::class)->clientSources();
    }

    /** Declares the sources through an integration, the way a package does. */
    private function declare(ClosureClientSource ...$sources): void
    {
        $_SERVER['CLIENTSRC_TOKEN'] ??= 'a-value';
        ClientSourcesIntegration::$sources = [...ClientSourcesIntegration::$sources, ...$sources];

        $this->app->tag([ClientSourcesIntegration::class], IntegrationRegistry::TAG);
        $this->app->instance(IntegrationRegistry::class, new IntegrationRegistry($this->app, new EnvInstanceResolver, __DIR__.'/does-not-exist'));
    }

    /** @return array{int, string} */
    private function sync(?string $source = null): array
    {
        $code = Artisan::call('iacman:sync-clients', $source === null ? [] : ['source' => $source]);

        return [$code, Artisan::output()];
    }
}
