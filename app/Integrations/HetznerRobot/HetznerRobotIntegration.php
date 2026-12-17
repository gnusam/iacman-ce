<?php

namespace App\Integrations\HetznerRobot;

use IacMan\Contracts\Collector;
use IacMan\Contracts\CollectorIntegration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Data\EnvField;
use IacMan\Data\InstanceConfig;

/**
 * Hetzner Robot, the dedicated servers of one account. Configured by HETZNER_ROBOT_USER and
 * HETZNER_ROBOT_PASSWORD, the web service user created in the Robot console; another account is
 * another instance (HETZNER_ROBOT_INSTANCES=default,second with HETZNER_ROBOT_SECOND_USER).
 */
final class HetznerRobotIntegration implements CollectorIntegration
{
    public function key(): string
    {
        return 'hetzner_robot';
    }

    public function label(): string
    {
        return __('integration_hetzner_robot.label');
    }

    public function envPrefix(): string
    {
        return 'HETZNER_ROBOT';
    }

    public function envFields(): array
    {
        return [
            new EnvField('USER'),
            new EnvField('PASSWORD', secret: true),
        ];
    }

    public function multiInstance(): bool
    {
        return true;
    }

    /** The API has no price, but the costs of the servers are typed or read from invoices. */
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
        return new HetznerRobotCollector($instance);
    }
}
