<?php

namespace Tests\Fixtures;

use Filament\Contracts\Plugin;
use Filament\Panel;
use IacMan\Contracts\ClientSource;
use IacMan\Contracts\Integration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Contracts\SalesSource;
use IacMan\Data\EnvField;
use Illuminate\Console\Scheduling\Schedule;

/**
 * An integration that declares one of everything, configured by FAKE_TOKEN. boot() calls
 * are counted so that a test can prove an inactive integration is never booted.
 */
class FakeIntegration implements Integration
{
    public static int $boots = 0;

    public function key(): string
    {
        return 'fake';
    }

    public function label(): string
    {
        return 'Fake';
    }

    public function envPrefix(): string
    {
        return 'FAKE';
    }

    public function envFields(): array
    {
        return [new EnvField('TOKEN', secret: true)];
    }

    public function multiInstance(): bool
    {
        return false;
    }

    public function boot(IntegrationContext $context): void
    {
        self::$boots++;

        $context->commands([FakeCommand::class]);
        $context->schedule(fn (Schedule $schedule) => $schedule->command('fake:ping')->hourly());
        $context->filamentPlugin($this->plugin());
        $context->replaceResource('Kernel\\Resource', 'Fake\\Resource');
        $context->resourceType('fake_thing', 'fake.thing', 'heroicon-o-cube', 'primary');
        $context->resourceFilter(fn ($resource, $provider): bool => true);
        $context->clientSource(new class implements ClientSource
        {
            public function key(): string
            {
                return 'fake';
            }

            public function clients(): iterable
            {
                return [];
            }
        });
        $context->salesSource(new class implements SalesSource
        {
            public function key(): string
            {
                return 'fake';
            }

            public function isReachable(): bool
            {
                return true;
            }

            public function linesForClient(string $clientExternalId, \DateTimeImmutable $since): iterable
            {
                return [];
            }
        });
    }

    protected function plugin(): Plugin
    {
        return new class implements Plugin
        {
            public function getId(): string
            {
                return 'fake';
            }

            public function register(Panel $panel): void {}

            public function boot(Panel $panel): void {}
        };
    }
}
