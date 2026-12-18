<?php

namespace App\Support;

use App\Models\Provider;
use App\Models\Resource;
use App\Models\Server;
use IacMan\Contracts\CollectorIntegration;
use IacMan\Data\DiscoveredResource;
use IacMan\Data\InstanceConfig;
use IacMan\Support\EnvInstanceResolver;
use IacMan\Support\IntegrationRegistry;
use IacMan\Support\RawRedactor;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the `providers` table in step with the environment and writes what a collector found
 * into `resources`. It is the only place that stores collected data, so the rules that keep
 * it safe (no secret in `raw`, a typed or invoiced cost never wiped by an API without prices)
 * live here and apply to every collector.
 */
final class ProviderSync
{
    public function __construct(
        private readonly IntegrationRegistry $registry,
        private readonly EnvInstanceResolver $resolver,
    ) {}

    /**
     * One provider per configured instance of every active collector integration, created when
     * missing. An existing provider is never rewritten: its label, account, enabled flag and
     * billable flag may have been edited by hand. A provider whose instance left the
     * environment is not returned, so it is neither collected nor modified.
     *
     * @return list<array{provider: Provider, integration: CollectorIntegration, instance: InstanceConfig}>
     */
    public function sync(): array
    {
        $targets = [];

        foreach ($this->configured() as ['integration' => $integration, 'instance' => $instance]) {
            $provider = Provider::firstOrCreate(['key' => $instance->providerKey()], [
                'kind' => $integration->key(),
                'label' => $instance->name === 'default' ? $integration->label() : "{$integration->label()} ({$instance->name})",
                'account' => $integration->envPrefix(),
                'billable' => $integration->billable(),
                'enabled' => true,
                // Names the instance only: this column is displayed and must never hold a secret.
                'config' => ['instance' => $instance->name],
            ]);

            $targets[] = ['provider' => $provider, 'integration' => $integration, 'instance' => $instance];
        }

        return $targets;
    }

    /**
     * The keys of the providers whose instance is in the environment. Creates nothing.
     *
     * @return list<string>
     */
    public function configuredKeys(): array
    {
        return array_map(fn (array $target) => $target['instance']->providerKey(), $this->configured());
    }

    /** @return list<array{integration: CollectorIntegration, instance: InstanceConfig}> */
    private function configured(): array
    {
        $configured = [];

        foreach ($this->registry->active() as $integration) {
            if (! $integration instanceof CollectorIntegration) {
                continue;
            }

            foreach ($this->resolver->resolve($integration) as $instance) {
                $configured[] = ['integration' => $integration, 'instance' => $instance];
            }
        }

        return $configured;
    }

    /**
     * Upserts what the provider returned, then dates the collection, all or nothing: a
     * failure half way leaves `last_collected_at` and every row as they were.
     *
     * @param  list<DiscoveredResource>  $resources
     */
    public function refresh(Provider $provider, array $resources): int
    {
        $previous = $provider->last_collected_at;
        $now = now();

        DB::beginTransaction();

        try {
            $servers = $this->serversNamed($resources);

            foreach ($resources as $discovered) {
                $this->store($provider, $discovered, $now, $servers);
            }

            $provider->last_collected_at = $now;
            $provider->save();

            DB::commit();
        } catch (\Throwable $error) {
            DB::rollBack();
            $provider->last_collected_at = $previous;
            $provider->syncOriginal();

            throw $error;
        }

        return count($resources);
    }

    /**
     * The ids of the logical servers the resources say they run on, by exact name. A server is
     * never created here: a name nobody typed in is simply not in the map.
     *
     * @param  list<DiscoveredResource>  $resources
     * @return array<string, int>
     */
    private function serversNamed(array $resources): array
    {
        $names = array_values(array_unique(array_filter(array_map(fn (DiscoveredResource $discovered) => $discovered->hostedOnServer, $resources))));

        if ($names === []) {
            return [];
        }

        return Server::whereIn('name', $names)->pluck('id', 'name')->all();
    }

    /** @param  array<string, int>  $servers  id by name, from serversNamed() */
    private function store(Provider $provider, DiscoveredResource $discovered, \DateTimeInterface $now, array $servers): void
    {
        $resource = Resource::firstOrNew([
            'provider_id' => $provider->id,
            'external_id' => $discovered->externalId,
        ]);

        if (! $resource->exists) {
            $resource->first_seen_at = $now;
        }

        $attributes = $discovered->toAttributes();
        unset($attributes['external_id']);

        // The object may have been built without fromArray(): redact again before the database.
        $attributes['raw'] = RawRedactor::redact($attributes['raw'] ?? []);
        $attributes['specs'] = RawRedactor::redact($attributes['specs'] ?? []);

        // The column is not nullable and defaults to EUR: no currency from the API means "keep".
        // So does no price: a currency qualifies a price, and the one stored belongs to the figure
        // somebody typed.
        if ($attributes['currency'] === null || $attributes['monthly_cost'] === null) {
            unset($attributes['currency']);
        }

        // A cost typed by hand or read from an invoice is authoritative: an API that does not
        // know prices must neither null it nor claim it as its own.
        if ($attributes['monthly_cost'] === null && $resource->cost_source !== null) {
            unset($attributes['monthly_cost'], $attributes['cost_source']);
        }

        // A collector that names a server states where the resource runs, so the link follows it on
        // every pass, and goes back to null when the name is no longer known. One that names none
        // says nothing: a link set by hand stays.
        if ($discovered->hostedOnServer !== null) {
            $attributes['hosted_on_server_id'] = $servers[$discovered->hostedOnServer] ?? null;
        }

        $resource->fill($attributes);

        // Seen again at the provider: it did not disappear for good.
        $resource->decommissioned_at = null;
        $resource->last_seen_at = $now;
        $resource->save();
    }
}
