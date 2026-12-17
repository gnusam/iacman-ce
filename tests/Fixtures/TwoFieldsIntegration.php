<?php

namespace Tests\Fixtures;

use IacMan\Contracts\Integration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Data\EnvField;

/** Two required fields (one secret) and an optional one with a default, several accounts allowed. */
class TwoFieldsIntegration implements Integration
{
    public function key(): string
    {
        return 'two_fields';
    }

    public function label(): string
    {
        return 'Two fields';
    }

    public function envPrefix(): string
    {
        return 'TWOF';
    }

    public function envFields(): array
    {
        return [
            new EnvField('USER'),
            new EnvField('PASSWORD', secret: true),
            new EnvField('REGION', required: false, default: 'eu'),
        ];
    }

    public function multiInstance(): bool
    {
        return true;
    }

    public function boot(IntegrationContext $context): void {}
}
