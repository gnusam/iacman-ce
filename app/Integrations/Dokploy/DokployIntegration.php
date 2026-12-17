<?php

namespace App\Integrations\Dokploy;

use IacMan\Contracts\Collector;
use IacMan\Contracts\CollectorIntegration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Data\EnvField;
use IacMan\Data\InstanceConfig;

/**
 * Dokploy, the applications and composes that run on one Dokploy host. Configured by DOKPLOY_URL,
 * DOKPLOY_API_KEY and, optionally, DOKPLOY_SERVER, the name of the logical server the host
 * runs on: without it no resource is linked to a server. Each Dokploy host is its own instance
 * (DOKPLOY_INSTANCES=main,other with DOKPLOY_MAIN_URL and DOKPLOY_OTHER_URL).
 */
final class DokployIntegration implements CollectorIntegration
{
    public function key(): string
    {
        return 'dokploy';
    }

    public function label(): string
    {
        return __('integration_dokploy.label');
    }

    public function envPrefix(): string
    {
        return 'DOKPLOY';
    }

    public function envFields(): array
    {
        return [
            new EnvField('URL'),
            new EnvField('API_KEY', secret: true),
            new EnvField('SERVER', required: false),
        ];
    }

    public function multiInstance(): bool
    {
        return true;
    }

    /** The applications have no cost of their own: the cost is a share of the server. */
    public function billable(): bool
    {
        return false;
    }

    public function boot(IntegrationContext $context): void
    {
        // Nothing to declare: the type it returns is the kernel's.
    }

    public function collector(InstanceConfig $instance): Collector
    {
        return new DokployCollector($instance);
    }
}
