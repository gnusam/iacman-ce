<?php

namespace IacMan\Contracts;

use Filament\Contracts\Plugin;
use IacMan\Data\InstanceConfig;
use Illuminate\Console\Command;

/**
 * What the kernel hands to Integration::boot(): the configured instances and the
 * extension points an active integration can register on.
 */
interface IntegrationContext
{
    /** @return list<InstanceConfig> */
    public function instances(): array;

    /** @param list<class-string<Command>> $commandClasses */
    public function commands(array $commandClasses): void;

    /** The callback receives the scheduler: fn (Schedule $schedule): void. */
    public function schedule(\Closure $callback): void;

    public function filamentPlugin(Plugin $plugin): void;

    public function replaceResource(string $kernelResource, string $replacement): void;

    public function resourceType(string $key, string $labelKey, string $icon, string $color): void;

    /** fn (DiscoveredResource $r, Provider $p): bool; returning false drops the resource. */
    public function resourceFilter(\Closure $filter): void;

    public function clientSource(ClientSource $source): void;

    /** @experimental */
    public function salesSource(SalesSource $source): void;
}
