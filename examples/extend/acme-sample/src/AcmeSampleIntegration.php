<?php

namespace Acme\Sample;

use IacMan\Contracts\Integration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Data\EnvField;

/** Configured by ACME_SAMPLE_TOKEN. It declares a client source and a page, nothing else. */
final class AcmeSampleIntegration implements Integration
{
    public function key(): string
    {
        return 'acme_sample';
    }

    public function label(): string
    {
        return 'Acme sample';
    }

    public function envPrefix(): string
    {
        return 'ACME_SAMPLE';
    }

    public function envFields(): array
    {
        return [new EnvField('TOKEN', secret: true)];
    }

    public function multiInstance(): bool
    {
        return false;
    }

    /** Called only when the integration is configured: no SQL and no network call here. */
    public function boot(IntegrationContext $context): void
    {
        $context->clientSource(new AcmeSampleClientSource($context->instances()[0]));
        $context->filamentPlugin(new AcmeSamplePlugin);
    }
}
