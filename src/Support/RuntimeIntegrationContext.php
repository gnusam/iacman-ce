<?php

namespace IacMan\Support;

use Filament\Contracts\Plugin;
use IacMan\Contracts\ClientSource;
use IacMan\Contracts\Integration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Contracts\SalesSource;
use IacMan\Data\InstanceConfig;
use Illuminate\Console\Command;

/**
 * What one active integration declared in boot(). The registry merges the declarations of
 * every active integration; an inactive one never gets a context.
 */
final class RuntimeIntegrationContext implements IntegrationContext
{
    /** @var list<class-string<Command>> */
    private array $commands = [];

    /** @var list<\Closure> */
    private array $schedules = [];

    /** @var list<Plugin> */
    private array $plugins = [];

    /** @var array<string, string> */
    private array $replacements = [];

    /** @var array<string, array{labelKey: string, icon: string, color: string}> */
    private array $resourceTypes = [];

    /** @var list<\Closure> */
    private array $resourceFilters = [];

    /** @var list<ClientSource> */
    private array $clientSources = [];

    /** @var list<SalesSource> */
    private array $salesSources = [];

    /** @param list<InstanceConfig> $instances */
    public function __construct(private readonly Integration $integration, private readonly array $instances) {}

    public function instances(): array
    {
        return $this->instances;
    }

    public function commands(array $commandClasses): void
    {
        foreach ($commandClasses as $class) {
            if (! is_string($class) || ! is_subclass_of($class, Command::class)) {
                throw new \LogicException($this->prefix().'commands() expects class names of Illuminate\Console\Command subclasses.');
            }
            $this->commands[] = $class;
        }
    }

    public function schedule(\Closure $callback): void
    {
        $this->schedules[] = $callback;
    }

    public function filamentPlugin(Plugin $plugin): void
    {
        $this->plugins[] = $plugin;
    }

    public function replaceResource(string $kernelResource, string $replacement): void
    {
        if ($kernelResource === '' || $replacement === '') {
            throw new \LogicException($this->prefix().'replaceResource() expects two class names.');
        }
        $this->replacements[ltrim($kernelResource, '\\')] = ltrim($replacement, '\\');
    }

    public function resourceType(string $key, string $labelKey, string $icon, string $color): void
    {
        if (preg_match('/\A[a-z][a-z0-9_]*\z/', $key) !== 1) {
            throw new \LogicException($this->prefix()."the resource type key \"{$key}\" must match [a-z][a-z0-9_]*.");
        }
        $this->resourceTypes[$key] = ['labelKey' => $labelKey, 'icon' => $icon, 'color' => $color];
    }

    public function resourceFilter(\Closure $filter): void
    {
        $this->resourceFilters[] = $filter;
    }

    public function clientSource(ClientSource $source): void
    {
        // clients.source = 'manual' marks the clients typed in the interface, which no source may touch.
        if ($source->key() === 'manual') {
            throw new \LogicException($this->prefix().'the client source key "manual" is reserved for the clients typed in the interface.');
        }
        $this->clientSources[] = $source;
    }

    public function salesSource(SalesSource $source): void
    {
        $this->salesSources[] = $source;
    }

    public function integration(): Integration
    {
        return $this->integration;
    }

    /** @return list<class-string<Command>> */
    public function declaredCommands(): array
    {
        return $this->commands;
    }

    /** @return list<\Closure> */
    public function declaredSchedules(): array
    {
        return $this->schedules;
    }

    /** @return list<Plugin> */
    public function declaredPlugins(): array
    {
        return $this->plugins;
    }

    /** @return array<string, string> kernel resource class => replacement class */
    public function declaredReplacements(): array
    {
        return $this->replacements;
    }

    /** @return array<string, array{labelKey: string, icon: string, color: string}> */
    public function declaredResourceTypes(): array
    {
        return $this->resourceTypes;
    }

    /** @return list<\Closure> */
    public function declaredResourceFilters(): array
    {
        return $this->resourceFilters;
    }

    /** @return list<ClientSource> */
    public function declaredClientSources(): array
    {
        return $this->clientSources;
    }

    /** @return list<SalesSource> */
    public function declaredSalesSources(): array
    {
        return $this->salesSources;
    }

    private function prefix(): string
    {
        return "Integration {$this->integration->key()}: ";
    }
}
