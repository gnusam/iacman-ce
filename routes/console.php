<?php

use IacMan\Support\IntegrationRegistry;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The schedules of the active integrations are added by IntegrationServiceProvider; an
// inactive integration has none. Each overlap mutex expires shortly after the command should
// have ended, so that a killed scheduler blocks the next run for minutes, not for the 24 hours
// Laravel defaults to. The expiry is only that safety net: the inventory lock is what keeps
// iacman:collect and iacman:reconcile-gone from writing at the same time.

// Collects first, so that the reconciliation that follows reads fresh last_seen_at dates.
// The expiry stays under the hour, or a stuck mutex would swallow the next run.
Schedule::command('iacman:collect')->hourly()->withoutOverlapping(50);

// Waits for a collection still running at minute 2 (--wait defaults to 10 minutes).
Schedule::command('iacman:reconcile-gone')->hourlyAt(2)->withoutOverlapping(15);

Schedule::command('iacman:link-servers')->hourlyAt(5)->withoutOverlapping(10);

// Only an integration that declares a client source gives iacman:sync-clients something to do.
if (app(IntegrationRegistry::class)->clientSources() !== []) {
    Schedule::command('iacman:sync-clients')->dailyAt('05:00')->withoutOverlapping(60);
}
