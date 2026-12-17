<?php

namespace Tests\Fixtures;

use IacMan\Contracts\ClientSource;
use IacMan\Contracts\Integration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Data\EnvField;

/** An integration that declares whatever client sources the test put in $sources, configured by CLIENTSRC_TOKEN. */
class ClientSourcesIntegration implements Integration
{
    /** @var list<ClientSource> */
    public static array $sources = [];

    public function key(): string
    {
        return 'client_sources';
    }

    public function label(): string
    {
        return 'Client sources';
    }

    public function envPrefix(): string
    {
        return 'CLIENTSRC';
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
        foreach (self::$sources as $source) {
            $context->clientSource($source);
        }
    }
}
