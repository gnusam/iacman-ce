<?php

namespace Tests\Feature;

use App\Providers\IntegrationServiceProvider;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Facade;
use Tests\Fixtures\FakeIntegration;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['FAKE_TOKEN']);

        parent::tearDown();
    }

    public function test_without_any_integration_only_the_three_kernel_commands_are_scheduled(): void
    {
        $this->assertSame(
            ['iacman:collect', 'iacman:reconcile-gone', 'iacman:link-servers'],
            $this->commands($this->app->make(Schedule::class)),
        );

        $this->artisan('schedule:list')
            ->expectsOutputToContain('iacman:collect')
            ->expectsOutputToContain('iacman:reconcile-gone')
            ->expectsOutputToContain('iacman:link-servers')
            ->doesntExpectOutputToContain('iacman:sync-clients')
            ->assertSuccessful();
    }

    public function test_collect_runs_before_reconcile_gone_within_the_hour(): void
    {
        $events = $this->events($this->app->make(Schedule::class));

        $this->assertSame('0 * * * *', $events['iacman:collect']->expression);
        $this->assertSame('2 * * * *', $events['iacman:reconcile-gone']->expression);
        $this->assertSame('5 * * * *', $events['iacman:link-servers']->expression);
    }

    public function test_every_command_is_protected_by_a_short_overlap_mutex(): void
    {
        foreach ($this->events($this->app->make(Schedule::class)) as $command => $event) {
            $this->assertTrue($event->withoutOverlapping, "$command has no overlap mutex");
            $this->assertLessThan(60, $event->expiresAt, "$command keeps its mutex for an hour or more");
        }
    }

    public function test_an_integration_without_its_variables_adds_no_schedule_at_all(): void
    {
        $schedule = $this->scheduleWith(FakeIntegration::class);

        $this->assertSame(['iacman:collect', 'iacman:reconcile-gone', 'iacman:link-servers'], $this->commands($schedule));
    }

    public function test_an_active_client_source_schedules_the_daily_sync_and_the_integration_schedules(): void
    {
        $_SERVER['FAKE_TOKEN'] = 'a-value';

        $schedule = $this->scheduleWith(FakeIntegration::class);

        $this->assertEqualsCanonicalizing(
            ['iacman:collect', 'iacman:reconcile-gone', 'iacman:link-servers', 'iacman:sync-clients', 'fake:ping'],
            $this->commands($schedule),
        );

        $sync = $this->events($schedule)['iacman:sync-clients'];
        $this->assertSame('0 5 * * *', $sync->expression);
        $this->assertTrue($sync->withoutOverlapping);
    }

    /**
     * A fresh schedule built the way a boot does it: the integration is tagged, the provider
     * boots the registry and hands it the schedules, then the console routes run again.
     */
    private function scheduleWith(string $integration): Schedule
    {
        $schedule = new Schedule;
        $this->app->instance(Schedule::class, $schedule);
        Facade::clearResolvedInstance(Schedule::class);

        $this->app->tag([$integration], IntegrationRegistry::TAG);

        $provider = new IntegrationServiceProvider($this->app);
        $provider->register();
        $provider->boot();

        require base_path('routes/console.php');

        return $schedule;
    }

    /** @return list<string> the artisan command of each event, without the php and artisan prefix */
    private function commands(Schedule $schedule): array
    {
        return array_keys($this->events($schedule));
    }

    /** @return array<string, Event> */
    private function events(Schedule $schedule): array
    {
        $events = [];

        foreach ($schedule->events() as $event) {
            preg_match("/'artisan' (\S+)/", $event->command, $match);
            $events[trim($match[1], "'")] = $event;
        }

        return $events;
    }
}
