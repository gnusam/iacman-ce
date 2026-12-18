<?php

namespace Tests\Feature;

use App\Providers\IntegrationServiceProvider;
use IacMan\Contracts\Integration;
use IacMan\Support\EnvInstanceResolver;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Tests\Fixtures\FakeIntegration;
use Tests\Fixtures\KernelFixtureResource;
use Tests\Fixtures\ReplacementFixtureResource;
use Tests\TestCase;

class IntegrationRegistryTest extends TestCase
{
    /** @var list<string> */
    private array $variables = [];

    protected function setUp(): void
    {
        parent::setUp();

        FakeIntegration::$boots = 0;
    }

    protected function tearDown(): void
    {
        foreach ($this->variables as $name) {
            unset($_SERVER[$name]);
        }

        parent::tearDown();
    }

    public function test_an_integration_without_variables_declares_nothing_and_is_never_booted(): void
    {
        $registry = $this->registry([FakeIntegration::class]);

        $this->assertCount(1, $registry->installed());
        $this->assertSame([], $registry->active());
        $this->assertSame(0, FakeIntegration::$boots);
        $this->assertSame([], $registry->commands());
        $this->assertSame([], $registry->schedules());
        $this->assertSame([], $registry->plugins());
        $this->assertSame([], $registry->replacements());
        $this->assertSame([], $registry->resourceTypes());
        $this->assertSame([], $registry->resourceFilters());
        $this->assertSame([], $registry->clientSources());
        $this->assertSame([], $registry->salesSources());
    }

    public function test_the_same_integration_with_its_variables_declares_everything(): void
    {
        $this->env(['FAKE_TOKEN' => 'a-value']);
        $registry = $this->registry([FakeIntegration::class]);

        $this->assertCount(1, $registry->active());
        $this->assertSame(1, FakeIntegration::$boots);
        $this->assertCount(1, $registry->commands());
        $this->assertCount(1, $registry->schedules());
        $this->assertCount(1, $registry->plugins());
        $this->assertSame([KernelFixtureResource::class => ReplacementFixtureResource::class], $registry->replacements());
        $this->assertSame(['fake_thing' => ['labelKey' => 'fake.thing', 'icon' => 'heroicon-o-cube', 'color' => 'primary']], $registry->resourceTypes());
        $this->assertCount(1, $registry->resourceFilters());
        $this->assertCount(1, $registry->clientSources());
        $this->assertCount(1, $registry->salesSources());

        $registry->boot();
        $this->assertSame(1, FakeIntegration::$boots, 'boot() runs once per integration');
    }

    public function test_only_the_active_integration_is_booted(): void
    {
        $this->env(['DROPIN_TOKEN' => 'a-value']);
        $registry = $this->registry([FakeIntegration::class], __DIR__.'/../Fixtures/Integrations', 'Tests\\Fixtures\\Integrations');

        $this->assertSame(['dropin', 'fake'], $this->keys($registry->installed()));
        $this->assertSame(['dropin'], $this->keys($registry->active()));
        $this->assertSame(1, FakeIntegration::$boots);
    }

    public function test_an_integration_dropped_in_the_integrations_folder_is_found(): void
    {
        $registry = $this->registry([], __DIR__.'/../Fixtures/Integrations', 'Tests\\Fixtures\\Integrations');

        $this->assertSame(['dropin'], $this->keys($registry->installed()));
    }

    public function test_a_missing_integrations_folder_means_none(): void
    {
        $this->assertSame([], $this->registry([], __DIR__.'/does-not-exist')->installed());
    }

    public function test_an_integration_tagged_by_a_third_party_service_provider_is_seen(): void
    {
        $this->app->register(new class($this->app) extends ServiceProvider
        {
            public function register(): void
            {
                $this->app->tag([FakeIntegration::class], 'iacman.integrations');
            }
        });
        $this->env(['FAKE_TOKEN' => 'a-value']);

        $registry = new IntegrationRegistry($this->app, new EnvInstanceResolver, __DIR__.'/does-not-exist');

        $this->assertSame(['fake'], $this->keys($registry->active()));
    }

    public function test_a_class_found_by_both_routes_counts_once(): void
    {
        $registry = $this->registry(
            ['Tests\\Fixtures\\Integrations\\Dropin\\DropinIntegration'],
            __DIR__.'/../Fixtures/Integrations',
            'Tests\\Fixtures\\Integrations',
        );

        $this->assertSame(['dropin'], $this->keys($registry->installed()));
    }

    public function test_two_integrations_with_the_same_key_fail_at_boot(): void
    {
        $this->app->bind('duplicate-fake', fn () => new class extends FakeIntegration {});
        $registry = $this->registry([FakeIntegration::class, 'duplicate-fake']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('both declare the key "fake"');
        $registry->boot();
    }

    public function test_a_key_that_breaks_the_pattern_is_refused(): void
    {
        $this->app->bind('bad-key', fn () => new class extends FakeIntegration
        {
            public function key(): string
            {
                return 'Bad-Key';
            }
        });
        $registry = $this->registry(['bad-key']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must match [a-z][a-z0-9_]*');
        $registry->installed();
    }

    public function test_two_active_integrations_cannot_claim_the_same_resource_type(): void
    {
        $this->env(['FAKE_TOKEN' => 'a-value', 'OTHER_TOKEN' => 'a-value']);
        $this->app->bind('other', fn () => new class extends FakeIntegration
        {
            public function key(): string
            {
                return 'other';
            }

            public function envPrefix(): string
            {
                return 'OTHER';
            }
        });
        $registry = $this->registry([FakeIntegration::class, 'other']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('both declare the resource type "fake_thing"');
        $registry->boot();
    }

    public function test_the_service_provider_hands_commands_and_schedules_to_laravel(): void
    {
        $this->env(['FAKE_TOKEN' => 'a-value']);
        $this->app->tag([FakeIntegration::class], IntegrationRegistry::TAG);

        $provider = new IntegrationServiceProvider($this->app);
        $provider->register();
        $provider->boot();

        $this->assertArrayHasKey('fake:ping', Artisan::all());
        $commands = array_map(fn ($event) => $event->command, $this->app->make(Schedule::class)->events());
        $this->assertTrue(
            collect($commands)->contains(fn (string $command) => str_contains($command, 'fake:ping')),
            'the integration schedule is registered',
        );
    }

    public function test_an_inactive_integration_adds_no_command_and_no_schedule_through_the_provider(): void
    {
        $this->app->tag([FakeIntegration::class], IntegrationRegistry::TAG);

        $provider = new IntegrationServiceProvider($this->app);
        $provider->register();
        $provider->boot();

        $this->assertArrayNotHasKey('fake:ping', Artisan::all());
        // routes/console.php adds the core schedule once the console routes are loaded: only
        // the events of the inactive integration must be absent.
        $commands = array_map(fn ($event) => $event->command, $this->app->make(Schedule::class)->events());
        $this->assertFalse(
            collect($commands)->contains(fn (string $command) => str_contains($command, 'fake:')),
            'an inactive integration schedules nothing',
        );
    }

    /**
     * A registry over the given integration bindings (read through the tag) and folder.
     *
     * @param  list<string>  $tagged
     */
    private function registry(array $tagged, ?string $directory = null, string $namespace = 'App\\Integrations'): IntegrationRegistry
    {
        if ($tagged !== []) {
            $this->app->tag($tagged, IntegrationRegistry::TAG);
        }

        return new IntegrationRegistry($this->app, new EnvInstanceResolver, $directory ?? __DIR__.'/does-not-exist', $namespace);
    }

    /**
     * @param  list<Integration>  $integrations
     * @return list<string>
     */
    private function keys(array $integrations): array
    {
        $keys = array_map(fn (Integration $integration) => $integration->key(), $integrations);
        sort($keys);

        return $keys;
    }

    /** @param  array<string, string>  $variables */
    private function env(array $variables): void
    {
        foreach ($variables as $name => $value) {
            $this->variables[] = $name;
            $_SERVER[$name] = $value;
        }
    }
}
