<?php

namespace Acme\Sample;

use Illuminate\Support\ServiceProvider;

/**
 * Discovered by Laravel through composer.json. Tagging the integration is all it takes:
 * IaCMan boots it only when ACME_SAMPLE_TOKEN is set.
 */
class AcmeSampleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([AcmeSampleIntegration::class], 'iacman.integrations');
    }
}
