<?php

namespace App\Integrations\HetznerCloud;

use IacMan\Contracts\Collector;
use IacMan\Contracts\CollectorIntegration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Data\EnvField;
use IacMan\Data\InstanceConfig;

/**
 * Hetzner Cloud, one project per API token. Configured by HCLOUD_TOKEN; a token only opens one
 * project, so another project is another instance (HCLOUD_INSTANCES=default,second with
 * HCLOUD_SECOND_TOKEN).
 */
final class HetznerCloudIntegration implements CollectorIntegration
{
    public function key(): string
    {
        return 'hetzner_cloud';
    }

    public function label(): string
    {
        return __('integration_hetzner_cloud.label');
    }

    public function envPrefix(): string
    {
        return 'HCLOUD';
    }

    public function envFields(): array
    {
        return [new EnvField('TOKEN', secret: true)];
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
        return new HetznerCloudCollector($instance);
    }
}
