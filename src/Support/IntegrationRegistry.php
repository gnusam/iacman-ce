<?php

namespace IacMan\Support;

use Filament\Contracts\Plugin;
use IacMan\Contracts\ClientSource;
use IacMan\Contracts\Integration;
use IacMan\Contracts\SalesSource;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;

/**
 * Finds the installed integrations, boots only the active ones and merges what they declare.
 *
 * Installed: a class implementing Integration under the integrations directory (one folder
 * per integration, no central list to edit), or tagged `iacman.integrations` by the service
 * provider of a Composer package. Active: at least one configured instance in the
 * environment. An inactive integration is never booted and contributes nothing.
 *
 * Everything is computed once, on first use, so a caller may ask for its share before the
 * service provider boots, as long as every provider has registered.
 */
final class IntegrationRegistry
{
    public const TAG = 'iacman.integrations';

    private const KEY = '/\A[a-z][a-z0-9_]*\z/';

    /** @var list<Integration>|null */
    private ?array $installed = null;

    /** @var array<string, RuntimeIntegrationContext> */
    private array $contexts = [];

    private bool $booted = false;

    public function __construct(
        private readonly Container $container,
        private readonly EnvInstanceResolver $resolver,
        private readonly string $directory,
        private readonly string $namespace = 'App\\Integrations',
    ) {}

    /**
     * Every installed integration, active or not.
     *
     * @return list<Integration>
     */
    public function installed(): array
    {
        if ($this->installed !== null) {
            return $this->installed;
        }

        $byClass = [];
        foreach ($this->discoveredClasses() as $class) {
            $byClass[$class] = $this->container->make($class);
        }
        foreach ($this->container->tagged(self::TAG) as $integration) {
            if (! $integration instanceof Integration) {
                throw new \LogicException(sprintf('Tag %s: %s does not implement %s.', self::TAG, get_debug_type($integration), Integration::class));
            }
            $byClass[$integration::class] ??= $integration;
        }

        $byKey = [];
        foreach ($byClass as $class => $integration) {
            $key = $integration->key();
            if (preg_match(self::KEY, $key) !== 1) {
                throw new \LogicException("Integration {$class}: the key \"{$key}\" must match [a-z][a-z0-9_]*.");
            }
            if (isset($byKey[$key])) {
                throw new \LogicException('Integrations '.$byKey[$key]::class." and {$class} both declare the key \"{$key}\".");
            }
            $byKey[$key] = $integration;
        }

        return $this->installed = array_values($byKey);
    }

    /**
     * The installed integrations with at least one configured instance.
     *
     * @return list<Integration>
     */
    public function active(): array
    {
        $this->boot();

        return array_values(array_map(fn (RuntimeIntegrationContext $context) => $context->integration(), $this->contexts));
    }

    /** Calls boot() on every active integration, once. */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;

        foreach ($this->installed() as $integration) {
            $instances = $this->resolver->resolve($integration);
            if ($instances === []) {
                continue;
            }

            $context = new RuntimeIntegrationContext($integration, $instances);
            $integration->boot($context);
            $this->contexts[$integration->key()] = $context;
        }

        $this->assertNoConflict();
    }

    /** @return list<class-string<Command>> */
    public function commands(): array
    {
        return $this->merge(fn (RuntimeIntegrationContext $c) => $c->declaredCommands());
    }

    /** @return list<\Closure> fn (Schedule $schedule): void */
    public function schedules(): array
    {
        return $this->merge(fn (RuntimeIntegrationContext $c) => $c->declaredSchedules());
    }

    /** @return list<Plugin> */
    public function plugins(): array
    {
        return $this->merge(fn (RuntimeIntegrationContext $c) => $c->declaredPlugins());
    }

    /** @return array<string, string> kernel resource class => replacement class */
    public function replacements(): array
    {
        return array_replace([], ...array_map(fn (RuntimeIntegrationContext $c) => $c->declaredReplacements(), $this->bootedContexts()));
    }

    /** @return array<string, array{labelKey: string, icon: string, color: string}> */
    public function resourceTypes(): array
    {
        return array_replace([], ...array_map(fn (RuntimeIntegrationContext $c) => $c->declaredResourceTypes(), $this->bootedContexts()));
    }

    /** @return list<\Closure> fn (DiscoveredResource $r, Provider $p): bool */
    public function resourceFilters(): array
    {
        return $this->merge(fn (RuntimeIntegrationContext $c) => $c->declaredResourceFilters());
    }

    /** @return list<ClientSource> */
    public function clientSources(): array
    {
        return $this->merge(fn (RuntimeIntegrationContext $c) => $c->declaredClientSources());
    }

    /** @return list<SalesSource> */
    public function salesSources(): array
    {
        return $this->merge(fn (RuntimeIntegrationContext $c) => $c->declaredSalesSources());
    }

    /** @return list<RuntimeIntegrationContext> */
    private function bootedContexts(): array
    {
        $this->boot();

        return array_values($this->contexts);
    }

    /**
     * @template T
     *
     * @param  \Closure(RuntimeIntegrationContext): list<T>  $declared
     * @return list<T>
     */
    private function merge(\Closure $declared): array
    {
        return array_merge([], ...array_map($declared, $this->bootedContexts()));
    }

    /**
     * Two integrations claiming the same resource type, the same kernel resource or the same
     * client source would silently depend on the order of discovery.
     */
    private function assertNoConflict(): void
    {
        $owners = [];
        foreach ($this->contexts as $key => $context) {
            $claims = [
                'resource type' => array_keys($context->declaredResourceTypes()),
                'replacement of' => array_keys($context->declaredReplacements()),
                'client source' => array_map(fn (ClientSource $source) => $source->key(), $context->declaredClientSources()),
                'sales source' => array_map(fn (SalesSource $source) => $source->key(), $context->declaredSalesSources()),
            ];

            foreach ($claims as $kind => $names) {
                foreach ($names as $name) {
                    if (isset($owners["{$kind} {$name}"])) {
                        throw new \LogicException("Integrations {$owners["{$kind} {$name}"]} and {$key} both declare the {$kind} \"{$name}\".");
                    }
                    $owners["{$kind} {$name}"] = $key;
                }
            }
        }
    }

    /** @return list<class-string<Integration>> */
    private function discoveredClasses(): array
    {
        if (! is_dir($this->directory)) {
            return [];
        }

        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen(rtrim($this->directory, '/')) + 1, -4);
            $class = rtrim($this->namespace, '\\').'\\'.str_replace('/', '\\', $relative);

            if (class_exists($class) && is_subclass_of($class, Integration::class) && (new \ReflectionClass($class))->isInstantiable()) {
                $classes[] = $class;
            }
        }
        sort($classes);

        return $classes;
    }
}
