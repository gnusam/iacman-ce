<?php

namespace Tests;

use IacMan\Support\EnvInstanceResolver;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The integrations shipped in app/Integrations are not what the other tests look at, and a
        // variable of the environment would activate one: they start from an empty directory.
        $this->discoverIntegrationsIn(__DIR__.'/Fixtures/NoIntegrations');
    }

    /** For the tests of a shipped integration: the registry reads app/Integrations again. */
    protected function useShippedIntegrations(): void
    {
        $this->discoverIntegrationsIn(app_path('Integrations'));
    }

    private function discoverIntegrationsIn(string $directory): void
    {
        $this->app->singleton(IntegrationRegistry::class, fn ($app) => new IntegrationRegistry(
            $app,
            $app->make(EnvInstanceResolver::class),
            $directory,
        ));
    }
}
