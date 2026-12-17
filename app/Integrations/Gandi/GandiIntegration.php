<?php

namespace App\Integrations\Gandi;

use IacMan\Contracts\Collector;
use IacMan\Contracts\CollectorIntegration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Data\EnvField;
use IacMan\Data\InstanceConfig;

/**
 * Gandi, the domains and certificates of one organization. Configured by GANDI_TOKEN, a personal
 * access token, and GANDI_SHARING_ID, the organization it is restricted to. A token opens the
 * organizations of its user, so each organization is its own instance
 * (GANDI_INSTANCES=default,2 with GANDI_2_TOKEN and GANDI_2_SHARING_ID).
 */
final class GandiIntegration implements CollectorIntegration
{
    public function key(): string
    {
        return 'gandi';
    }

    public function label(): string
    {
        return __('integration_gandi.label');
    }

    public function envPrefix(): string
    {
        return 'GANDI';
    }

    public function envFields(): array
    {
        return [
            new EnvField('TOKEN', secret: true),
            new EnvField('SHARING_ID', required: false),
        ];
    }

    public function multiInstance(): bool
    {
        return true;
    }

    public function billable(): bool
    {
        return true;
    }

    public function boot(IntegrationContext $context): void
    {
        // Nothing to declare: the types it returns are the kernel's.
    }

    public function collector(InstanceConfig $instance): Collector
    {
        return new GandiCollector($instance);
    }
}
