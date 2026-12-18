<?php

namespace Tests\Feature;

use App\Models\Provider;
use App\Models\Resource;
use App\Support\InventoryLock;
use IacMan\Data\DiscoveredResource;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Tests\Fixtures\FakeCollectorIntegration;
use Tests\TestCase;

/**
 * Time moves by hours here as it does between two scheduled collections: each test collects,
 * changes what the provider answers, collects again, then reconciles.
 */
class ReconcileGoneTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $variables = [];

    protected function setUp(): void
    {
        parent::setUp();

        FakeCollectorIntegration::reset();
        Carbon::setTestNow('2026-03-01 10:00:00');
        $this->configure(['FAKECLOUD_TOKEN' => 'a-token']);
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

    public function test_a_resource_missing_from_a_successful_collection_is_decommissioned_on_the_date_it_was_last_seen(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c']);
        $this->collectAt('11:00', ['a', 'b']);

        $output = $this->command('iacman:reconcile-gone', [], $status);

        $this->assertSame(0, $status);
        $this->assertSame(['c'], $this->decommissioned());
        $this->assertSame('2026-03-01 10:00:00', Resource::where('external_id', 'c')->firstOrFail()->decommissioned_at->toDateTimeString());
        $this->assertStringContainsString('fake-cloud: c.example.com (cloud_server) not returned since 2026-03-01 10:00.', $output);
        $this->assertStringContainsString('1 resource(s) marked as decommissioned.', $output);

        Carbon::setTestNow('2026-03-01 11:30:00');
        $this->assertStringContainsString('0 resource(s) marked', $this->command('iacman:reconcile-gone'), 'a second pass has nothing left to do');
    }

    public function test_a_resource_seen_shortly_before_the_last_collection_is_not_gone_yet(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c']);
        $this->collectAt('10:10', ['a', 'b']);

        $this->command('iacman:reconcile-gone');

        $this->assertSame([], $this->decommissioned());
    }

    public function test_a_resource_seen_again_is_active_again(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c']);
        $this->collectAt('11:00', ['a', 'b']);
        $this->command('iacman:reconcile-gone');
        $this->assertSame(['c'], $this->decommissioned());

        $this->collectAt('12:00', ['a', 'b', 'c']);
        $this->command('iacman:reconcile-gone');

        $this->assertSame([], $this->decommissioned());
    }

    public function test_a_failed_collection_decommissions_nothing(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c']);
        FakeCollectorIntegration::$behaviour['fake-cloud'] = fn () => throw new \RuntimeException('HTTP 503');
        Carbon::setTestNow('2026-03-01 11:00:00');
        $this->command('iacman:collect', [], $status);
        $this->assertSame(1, $status);

        $this->command('iacman:reconcile-gone');
        $this->command('iacman:reconcile-gone', ['provider' => 'fake-cloud', '--force' => true]);

        $this->assertSame([], $this->decommissioned());
    }

    public function test_a_collection_that_is_too_old_proves_nothing_even_with_force(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c']);
        $this->collectAt('11:00', ['a', 'b']);
        Carbon::setTestNow('2026-03-01 13:00:01');
        Log::spy();

        $output = $this->command('iacman:reconcile-gone', ['provider' => 'fake-cloud', '--force' => true], $status);

        $this->assertSame(0, $status);
        $this->assertSame([], $this->decommissioned());
        $this->assertStringContainsString('fake-cloud: no successful collection in the last 2 hours, skipped.', $output);
        // Also logged: nobody reads the output of a scheduled command.
        Log::shouldHaveReceived('warning')->once()->with(\Mockery::type('string'), ['provider' => 'fake-cloud', 'hours' => 2]);
    }

    public function test_a_disabled_provider_is_left_alone_even_with_force(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c']);
        $this->collectAt('11:00', ['a', 'b']);
        Provider::where('key', 'fake-cloud')->update(['enabled' => false]);

        $output = $this->command('iacman:reconcile-gone', ['provider' => 'fake-cloud', '--force' => true]);

        $this->assertSame([], $this->decommissioned());
        $this->assertStringContainsString('fake-cloud: disabled, skipped.', $output);
    }

    public function test_a_provider_whose_instance_left_the_environment_is_left_alone_even_with_force(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c']);
        $this->collectAt('11:00', ['a', 'b']);
        unset($_SERVER['FAKECLOUD_TOKEN']);

        $this->command('iacman:reconcile-gone', [], $status);
        $this->assertSame(0, $status);
        $output = $this->command('iacman:reconcile-gone', ['provider' => 'fake-cloud', '--force' => true], $status);

        $this->assertSame(1, $status);
        $this->assertSame([], $this->decommissioned());
        $this->assertStringContainsString('No configured provider has the key fake-cloud.', $output);
    }

    public function test_a_provider_that_was_never_collected_is_not_even_created(): void
    {
        $this->command('iacman:reconcile-gone', [], $status);

        $this->assertSame(0, $status);
        $this->assertSame(0, Provider::count());
    }

    public function test_an_empty_answer_after_ten_resources_marks_nothing_without_force(): void
    {
        $ten = range(1, 10);
        $this->collectAt('10:00', $ten);
        $this->collectAt('11:00', []);
        Log::spy();

        $output = $this->command('iacman:reconcile-gone', [], $status);

        $this->assertSame(0, $status);
        $this->assertSame([], $this->decommissioned());
        $this->assertStringContainsString('fake-cloud: the last collection missed 10 of 10 active resources, none was marked.', $output);
        $this->assertStringContainsString('iacman:reconcile-gone fake-cloud --force', $output);
        Log::shouldHaveReceived('warning')->once();

        // The next hour finds the same empty answer: still nothing.
        $this->collectAt('12:00', []);
        $this->command('iacman:reconcile-gone');
        $this->assertSame([], $this->decommissioned());

        $this->command('iacman:reconcile-gone', ['provider' => 'fake-cloud', '--force' => true]);
        $this->assertCount(10, $this->decommissioned());
    }

    public function test_the_breaker_trips_above_half_of_the_active_resources(): void
    {
        $this->collectAt('10:00', range(1, 10));
        $this->collectAt('11:00', range(1, 4));
        $this->command('iacman:reconcile-gone');
        $this->assertSame([], $this->decommissioned(), '6 of 10 is too many');

        $this->collectAt('12:00', range(1, 10));
        $this->collectAt('13:00', range(1, 5));
        $this->command('iacman:reconcile-gone');
        $this->assertCount(5, $this->decommissioned(), '5 of 10 is accepted');
    }

    public function test_resources_that_no_collection_returned_do_not_hide_an_empty_answer(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c', 'd']);
        $provider = Provider::where('key', 'fake-cloud')->firstOrFail();
        Resource::factory()->for($provider)->count(10)->create(['last_seen_at' => null]);
        Resource::factory()->for($provider)->count(10)->decommissioned()->create();
        $this->collectAt('11:00', []);

        $output = $this->command('iacman:reconcile-gone');

        $this->assertStringContainsString('missed 4 of 4 active resources', $output);
        $this->assertSame(10, Resource::whereNotNull('decommissioned_at')->count());

        $this->command('iacman:reconcile-gone', ['provider' => 'fake-cloud', '--force' => true]);
        $this->assertSame(10, Resource::whereNull('last_seen_at')->whereNull('decommissioned_at')->count(), 'typed by hand, never gone');
    }

    public function test_a_type_that_vanishes_altogether_is_held_back_and_the_others_are_not(): void
    {
        $volumes = ['vol-1' => 'volume', 'vol-2' => 'volume', 'vol-3' => 'volume'];
        $this->collectAt('10:00', [...range(1, 20), ...$volumes, 'lb' => 'load_balancer']);
        $this->collectAt('11:00', range(1, 19));

        $output = $this->command('iacman:reconcile-gone');

        // One server among others, and the only load balancer: ordinary deletions.
        $this->assertSame(['20', 'lb'], $this->decommissioned());
        $this->assertStringContainsString('fake-cloud: the last collection returned no volume at all, the 3 active ones were not marked.', $output);

        $this->command('iacman:reconcile-gone', ['provider' => 'fake-cloud', '--force' => true]);
        $this->assertSame(['20', 'lb', 'vol-1', 'vol-2', 'vol-3'], $this->decommissioned());
    }

    public function test_an_outage_at_one_provider_neither_stops_nor_follows_the_others(): void
    {
        $this->configure(['FAKECLOUD_INSTANCES' => 'default,second', 'FAKECLOUD_SECOND_TOKEN' => 'b-token']);
        FakeCollectorIntegration::$behaviour['fake-cloud-second'] = fn () => [$this->discovered('x'), $this->discovered('y')];
        $this->collectAt('10:00', ['a', 'b', 'c']);
        FakeCollectorIntegration::$behaviour['fake-cloud-second'] = fn () => [$this->discovered('x')];
        $this->collectAt('11:00', []);

        $this->command('iacman:reconcile-gone');
        $this->assertSame(['y'], $this->decommissioned());

        $this->command('iacman:reconcile-gone', ['provider' => 'fake-cloud-second', '--force' => true]);
        $this->assertSame(['y'], $this->decommissioned(), 'force covers the named provider only');
    }

    public function test_force_without_a_provider_is_refused(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c']);
        $this->collectAt('11:00', []);

        $output = $this->command('iacman:reconcile-gone', ['--force' => true], $status);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('--force needs the key of one provider', $output);
        $this->assertSame([], $this->decommissioned());
    }

    public function test_a_dry_run_lists_without_writing(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c']);
        $this->collectAt('11:00', ['a', 'b']);

        $output = $this->command('iacman:reconcile-gone', ['--dry-run' => true]);

        $this->assertStringContainsString('c.example.com', $output);
        $this->assertStringContainsString('1 resource(s) would be marked as decommissioned, nothing was written.', $output);
        $this->assertSame([], $this->decommissioned());
    }

    public function test_a_resource_seen_while_the_command_runs_is_not_marked(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c']);
        $this->collectAt('11:00', ['a', 'b']);

        $done = false;
        DB::listen(function ($query) use (&$done): void {
            if (! $done && str_starts_with($query->sql, 'select "id", "type"')) {
                $done = true;
                DB::table('resources')->where('external_id', 'c')->update(['last_seen_at' => now()]);
            }
        });
        $output = $this->command('iacman:reconcile-gone');

        $this->assertTrue($done, 'the resource was seen between the reading and the writing');
        $this->assertSame([], $this->decommissioned());
        $this->assertStringContainsString('0 resource(s) marked', $output);
    }

    public function test_neither_command_runs_while_another_one_holds_the_lock(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c']);
        $this->collectAt('11:00', ['a', 'b']);
        FakeCollectorIntegration::$calls = [];

        $other = new InventoryLock;
        $this->assertTrue($other->acquire());

        foreach (['iacman:collect', 'iacman:reconcile-gone'] as $command) {
            $output = $this->command($command, ['--wait' => 0], $status);
            $this->assertSame(1, $status, $command);
            $this->assertStringContainsString('Another run is writing the inventory, nothing was done.', $output);
        }
        $this->assertSame([], FakeCollectorIntegration::$calls);
        $this->assertSame([], $this->decommissioned());

        $other->release();

        $this->command('iacman:reconcile-gone', ['--wait' => 0], $status);
        $this->assertSame(0, $status);
        $this->assertSame(['c'], $this->decommissioned());
    }

    public function test_the_lock_covers_the_whole_collection_and_is_free_afterwards(): void
    {
        $during = null;
        FakeCollectorIntegration::$behaviour['fake-cloud'] = function () use (&$during): array {
            $during = (new InventoryLock)->acquire();

            throw new \RuntimeException('HTTP 503');
        };

        $this->command('iacman:collect', [], $status);

        $this->assertSame(1, $status);
        $this->assertFalse($during, 'held while the collector works');
        $this->assertTrue($this->lockIsFree(), 'freed after a failure');
    }

    public function test_releasing_the_lock_leaves_the_default_connection_alone(): void
    {
        $pid = DB::scalar('select pg_backend_pid()');

        $lock = new InventoryLock;
        $this->assertTrue($lock->acquire());
        $lock->release();
        $lock->release();

        $this->assertSame($pid, DB::scalar('select pg_backend_pid()'));
        $this->assertSame(1, DB::transactionLevel());
    }

    public function test_a_killed_process_does_not_keep_the_lock(): void
    {
        $process = $this->processHoldingTheLock();
        $this->assertFalse($this->lockIsFree());

        $process->signal(SIGKILL);
        $process->wait();

        $lock = new InventoryLock;
        $this->assertTrue($lock->acquire(5));
        $lock->release();
    }

    public function test_a_command_waits_for_the_holder_to_finish(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c']);
        $this->collectAt('11:00', ['a', 'b']);
        $this->processHoldingTheLock(seconds: 1);

        $this->command('iacman:reconcile-gone', ['--wait' => 10], $status);

        $this->assertSame(0, $status);
        $this->assertSame(['c'], $this->decommissioned());
    }

    public function test_the_report_follows_the_application_language(): void
    {
        $this->collectAt('10:00', ['a', 'b', 'c']);
        $this->collectAt('11:00', []);

        app()->setLocale('es');
        $this->assertStringContainsString('3 de los 3 recursos activos', $this->command('iacman:reconcile-gone'));

        app()->setLocale('fr');
        $this->assertStringContainsString('3 des 3 ressources actives', $this->command('iacman:reconcile-gone'));
    }

    /** Another PHP process, as the scheduler container would be one. */
    private function processHoldingTheLock(int $seconds = 60): Process
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            (require 'bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            echo (new App\Support\InventoryLock)->acquire() ? 'held' : 'refused';
            sleep((int) $argv[1]);
            PHP;

        $process = new Process([PHP_BINARY, '-r', $code, (string) $seconds], base_path(), [
            'DB_CONNECTION' => config('database.default'),
            'DB_DATABASE' => DB::connection()->getDatabaseName(),
        ]);
        $process->start();
        $process->waitUntil(fn (string $type, string $output) => $output !== '');
        $this->assertSame('held', $process->getOutput(), $process->getErrorOutput());

        return $process;
    }

    private function lockIsFree(): bool
    {
        $lock = new InventoryLock;
        $free = $lock->acquire();
        $lock->release();

        return $free;
    }

    /** @return list<string> */
    private function decommissioned(): array
    {
        return Resource::whereNotNull('decommissioned_at')->orderBy('external_id')->pluck('external_id')->all();
    }

    /**
     * @param  array<array-key, int|string>  $answer  external ids, or external id => type
     */
    private function collectAt(string $time, array $answer): void
    {
        FakeCollectorIntegration::$behaviour['fake-cloud'] = function () use ($answer): array {
            $found = [];
            foreach ($answer as $id => $type) {
                $found[] = is_int($id) ? $this->discovered((string) $type) : $this->discovered($id, $type);
            }

            return $found;
        };

        Carbon::setTestNow("2026-03-01 {$time}:00");
        $this->command('iacman:collect', [], $status);
        $this->assertSame(0, $status);
        Carbon::setTestNow(now()->addMinutes(2));
    }

    private function discovered(string $externalId, string $type = 'cloud_server'): DiscoveredResource
    {
        return new DiscoveredResource($externalId, $type, "{$externalId}.example.com");
    }

    /** @param  array<string, string>  $variables */
    private function configure(array $variables): void
    {
        foreach ($variables as $name => $value) {
            $this->variables[] = $name;
            $_SERVER[$name] = $value;
        }

        $this->app->tag([FakeCollectorIntegration::class], IntegrationRegistry::TAG);
    }

    /** @param  array<string, mixed>  $arguments */
    private function command(string $command, array $arguments = [], ?int &$status = null): string
    {
        $this->app->forgetInstance(IntegrationRegistry::class);
        $status = Artisan::call($command, $arguments);

        return Artisan::output();
    }
}
