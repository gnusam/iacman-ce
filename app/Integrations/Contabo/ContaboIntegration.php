<?php

namespace App\Integrations\Contabo;

use IacMan\Contracts\Collector;
use IacMan\Contracts\CollectorIntegration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Data\EnvField;
use IacMan\Data\InstanceConfig;

/**
 * Contabo, the VPS of one customer account. Configured by the four values of the API section of
 * the customer control panel: CONTABO_CLIENT_ID, CONTABO_CLIENT_SECRET, CONTABO_API_USER (the login
 * e-mail address) and CONTABO_API_PASSWORD. Another customer account is another instance
 * (CONTABO_INSTANCES=default,2 with CONTABO_2_CLIENT_ID and the three others); the default
 * instance keeps the plain variables and the provider key `contabo`.
 */
final class ContaboIntegration implements CollectorIntegration
{
    public function key(): string
    {
        return 'contabo';
    }

    public function label(): string
    {
        return __('integration_contabo.label');
    }

    public function envPrefix(): string
    {
        return 'CONTABO';
    }

    public function envFields(): array
    {
        return [
            new EnvField('CLIENT_ID'),
            new EnvField('CLIENT_SECRET', secret: true),
            new EnvField('API_USER'),
            new EnvField('API_PASSWORD', secret: true),
        ];
    }

    public function multiInstance(): bool
    {
        return true;
    }

    /** The API has no price, but the costs of the instances are typed by hand or read from invoices. */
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
        return new ContaboCollector($instance);
    }
}
