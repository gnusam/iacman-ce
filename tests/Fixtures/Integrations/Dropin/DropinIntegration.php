<?php

namespace Tests\Fixtures\Integrations\Dropin;

use IacMan\Contracts\IntegrationContext;
use Tests\Fixtures\FakeIntegration;

/** Found by the folder convention; configured by DROPIN_TOKEN. */
class DropinIntegration extends FakeIntegration
{
    public function key(): string
    {
        return 'dropin';
    }

    public function envPrefix(): string
    {
        return 'DROPIN';
    }

    public function boot(IntegrationContext $context): void
    {
        self::$boots++;
    }
}
