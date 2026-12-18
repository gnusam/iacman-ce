<?php

namespace App\Console\Commands;

use App\Models\Provider;
use App\Support\InventoryLock;
use App\Support\ProviderSync;
use IacMan\Contracts\CollectorIntegration;
use IacMan\Data\DiscoveredResource;
use IacMan\Data\InstanceConfig;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * iacman:collect: asks every collector of an active integration what its provider hosts and
 * refreshes the `resources` table. Upsert by (provider_id, external_id); last_seen_at is dated
 * on each pass, which is what iacman:reconcile-gone relies on.
 */
class CollectResources extends Command
{
    protected $signature = 'iacman:collect
        {provider? : Key of one provider (default: every enabled one)}
        {--wait=60 : Seconds to wait for another run that writes the inventory}';

    protected $description = 'Discover the resources of the configured providers and refresh the inventory';

    public function handle(IntegrationRegistry $registry, ProviderSync $sync, InventoryLock $lock): int
    {
        if (! $lock->acquire((int) $this->option('wait'))) {
            $this->error(__('collect.busy'));

            return self::FAILURE;
        }

        try {
            return $this->collect($registry, $sync);
        } finally {
            $lock->release();
        }
    }

    private function collect(IntegrationRegistry $registry, ProviderSync $sync): int
    {
        $targets = $sync->sync();

        if (($key = $this->argument('provider')) !== null) {
            $targets = array_values(array_filter($targets, fn (array $target) => $target['provider']->key === $key));

            if ($targets === []) {
                $this->error(__('collect.unknown_provider', ['key' => $key]));

                return self::FAILURE;
            }
        }

        $targets = array_values(array_filter($targets, function (array $target): bool {
            if ($target['provider']->enabled) {
                return true;
            }
            $this->line(__('collect.disabled', ['key' => $target['provider']->key]));

            return false;
        }));

        if ($targets === []) {
            $this->line(__('collect.none'));

            return self::SUCCESS;
        }

        $failures = 0;

        foreach ($targets as ['provider' => $provider, 'integration' => $integration, 'instance' => $instance]) {
            try {
                $count = $sync->refresh($provider, $this->discover($registry, $integration, $instance, $provider));
                $this->info(__('collect.done', ['key' => $provider->key, 'count' => $count]));
            } catch (\Throwable $error) {
                // Nothing was stored for this provider: last_collected_at keeps its old value.
                $failures++;
                $message = $this->scrub($error->getMessage(), $integration, $instance);
                $this->error(__('collect.failed', ['key' => $provider->key, 'message' => $message]));
                // Also logged: nobody reads the output of a scheduled command. The scrubbed message
                // only, never the exception, whose message and trace may quote a secret.
                Log::error('iacman:collect: collection failed, nothing was stored', ['provider' => $provider->key, 'message' => $message]);
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * What the collector found, minus what a resource filter of an integration rejects.
     *
     * @return list<DiscoveredResource>
     */
    private function discover(IntegrationRegistry $registry, CollectorIntegration $integration, InstanceConfig $instance, Provider $provider): array
    {
        $found = $integration->collector($instance)->discover();

        foreach ($found as $item) {
            if (! $item instanceof DiscoveredResource) {
                throw new \UnexpectedValueException('A collector must return DiscoveredResource objects, got '.get_debug_type($item).'.');
            }
        }

        $filters = $registry->resourceFilters();

        return array_values(array_filter(
            $found,
            fn (DiscoveredResource $item) => array_reduce($filters, fn (bool $keep, \Closure $filter) => $keep && $filter($item, $provider) !== false, true),
        ));
    }

    /** An error message may quote the request that failed: never print a secret of the instance. */
    private function scrub(string $message, CollectorIntegration $integration, InstanceConfig $instance): string
    {
        foreach ($integration->envFields() as $field) {
            $value = $field->secret ? $instance->get($field->name) : null;

            if ($value !== null && strlen($value) >= 4) {
                $message = str_replace($value, '***', $message);
            }
        }

        return $message;
    }
}
