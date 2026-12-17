<?php

namespace App\Providers;

use IacMan\Support\EnvInstanceResolver;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the integration registry into Laravel: boots the active integrations and hands
 * their commands and schedules to the framework. The Filament side (plugins, replaced
 * resources) is read from the registry by the admin panel.
 */
class IntegrationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(EnvInstanceResolver::class);
        $this->app->singleton(IntegrationRegistry::class, fn ($app) => new IntegrationRegistry(
            $app,
            $app->make(EnvInstanceResolver::class),
            app_path('Integrations'),
        ));
    }

    /**
     * Runs after every provider has registered, so a package's `iacman.integrations` tag
     * is already in place.
     */
    public function boot(): void
    {
        $registry = $this->app->make(IntegrationRegistry::class);
        $registry->boot();

        if ($registry->commands() !== []) {
            $this->commands($registry->commands());
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) use ($registry): void {
            foreach ($registry->schedules() as $callback) {
                $callback($schedule);
            }
        });
    }
}
