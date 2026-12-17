<?php

namespace Tests\Fixtures;

use App\Models\Provider;
use IacMan\Contracts\Collector;
use IacMan\Contracts\CollectorIntegration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Data\DiscoveredResource;
use IacMan\Data\EnvField;
use IacMan\Data\InstanceConfig;

/**
 * A collector integration that never touches the network: what each instance "discovers" is a
 * closure a test puts in $behaviour, keyed by provider key (fake-cloud, fake-cloud-second).
 * Configured by FAKECLOUD_TOKEN, several accounts allowed.
 */
class FakeCollectorIntegration implements CollectorIntegration
{
    /** @var array<string, \Closure(): list<DiscoveredResource>> */
    public static array $behaviour = [];

    /** Provider keys whose collector was asked to discover, in order. */
    public static array $calls = [];

    /** @var ?\Closure(DiscoveredResource, Provider): bool */
    public static ?\Closure $filter = null;

    public static bool $billable = true;

    public static function reset(): void
    {
        self::$behaviour = [];
        self::$calls = [];
        self::$filter = null;
        self::$billable = true;
    }

    public function key(): string
    {
        return 'fake_cloud';
    }

    public function label(): string
    {
        return 'Fake cloud';
    }

    public function envPrefix(): string
    {
        return 'FAKECLOUD';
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
        return self::$billable;
    }

    public function boot(IntegrationContext $context): void
    {
        if (self::$filter !== null) {
            $context->resourceFilter(self::$filter);
        }
    }

    public function collector(InstanceConfig $instance): Collector
    {
        $key = $instance->providerKey();

        return new class($key) implements Collector
        {
            public function __construct(private readonly string $key) {}

            public function discover(): array
            {
                FakeCollectorIntegration::$calls[] = $this->key;

                return (FakeCollectorIntegration::$behaviour[$this->key] ?? fn () => [])();
            }
        };
    }
}
