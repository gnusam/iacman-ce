<?php

namespace App\Console\Commands;

use App\Models\Provider;
use App\Models\Resource;
use App\Support\CostFigures;
use App\Support\InventoryLock;
use App\Support\ProviderSync;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * iacman:reconcile-gone: marks as decommissioned, on the date it was last seen, a resource that
 * its provider no longer returns. iacman:collect never touches a resource that is missing from
 * an answer, so a deleted server would stay active with its cost.
 *
 * A missing resource proves nothing by itself: the API may be down or answer with less than
 * everything. Nothing is concluded without a recent successful collection, and a circuit breaker
 * skips a provider that would lose most of its inventory. A resource marked by mistake comes
 * back by itself with the next collection that returns it.
 */
class ReconcileGone extends Command
{
    protected $signature = 'iacman:reconcile-gone
        {provider? : Key of one provider (default: every enabled one)}
        {--force : Mark them even when the circuit breaker objects, for the given provider only}
        {--dry-run : List what would be marked without writing anything}
        {--wait=600 : Seconds to wait for another run that writes the inventory}';

    protected $description = 'Mark as decommissioned the resources that their provider no longer returns';

    /** Beyond that, the last successful collection is too old to conclude anything. */
    private const MAX_COLLECT_AGE_HOURS = 2;

    /** A resource is missing when it was last seen this long before the last collection. */
    private const MARGIN_MINUTES = 10;

    public function handle(ProviderSync $sync, InventoryLock $lock): int
    {
        if ($this->option('force') && $this->argument('provider') === null) {
            $this->error(__('reconcile.force_needs_provider'));

            return self::FAILURE;
        }

        if (! $lock->acquire((int) $this->option('wait'))) {
            $this->error(__('collect.busy'));

            return self::FAILURE;
        }

        try {
            return $this->reconcile($sync);
        } finally {
            $lock->release();
        }
    }

    private function reconcile(ProviderSync $sync): int
    {
        $key = $this->argument('provider');
        $providers = Provider::whereIn('key', $sync->configuredKeys())
            ->when($key !== null, fn ($query) => $query->where('key', $key))
            ->orderBy('key')
            ->get();

        if ($key !== null && $providers->isEmpty()) {
            $this->error(__('collect.unknown_provider', ['key' => $key]));

            return self::FAILURE;
        }

        $count = 0;
        foreach ($providers as $provider) {
            if (! $provider->enabled) {
                $this->line(__('collect.disabled', ['key' => $provider->key]));
            } elseif ($provider->last_collected_at === null || $provider->last_collected_at->lt(now()->subHours(self::MAX_COLLECT_AGE_HOURS))) {
                $this->line(__('reconcile.stale', ['key' => $provider->key, 'hours' => self::MAX_COLLECT_AGE_HOURS]));
                Log::warning('iacman:reconcile-gone: no recent collection, nothing concluded', ['provider' => $provider->key, 'hours' => self::MAX_COLLECT_AGE_HOURS]);
            } else {
                $count += $this->mark($provider, $this->gone($provider));
            }
        }

        $this->info(__($this->option('dry-run') ? 'reconcile.would_mark' : 'reconcile.done', ['count' => $count]));

        return self::SUCCESS;
    }

    /**
     * The active resources that the last collection did not return, unless there are too many of
     * them to be believed. A resource typed by hand was never seen by a collection: it is never
     * gone, and it does not count as active either, or it would hide an empty answer.
     *
     * @return Collection<int, \App\Models\Resource>
     */
    private function gone(Provider $provider): Collection
    {
        $active = $provider->resources()
            ->whereNull('decommissioned_at')
            ->whereNotNull('last_seen_at')
            ->orderBy('type')->orderBy('name')->orderBy('id')
            ->get(['id', 'type', 'name', 'last_seen_at'])
            ->toBase();

        $limit = $provider->last_collected_at->copy()->subMinutes(self::MARGIN_MINUTES);
        [$gone, $seen] = $active->partition(fn (Resource $resource) => $resource->last_seen_at->lt($limit));

        if ($this->option('force')) {
            return $gone;
        }

        if ($gone->count() * 2 > $active->count()) {
            $this->objection('reconcile.breaker', ['key' => $provider->key, 'gone' => $gone->count(), 'active' => $active->count()]);

            return new Collection;
        }

        // An endpoint that answers with an empty list makes a whole type vanish, and a type may
        // weigh less than half of the provider. One resource alone is an ordinary deletion.
        foreach ($gone->groupBy('type') as $type => $missing) {
            if ($missing->count() > 1 && ! $seen->contains('type', $type)) {
                $this->objection('reconcile.type_breaker', ['key' => $provider->key, 'gone' => $missing->count(), 'type' => $type]);
                $gone = $gone->where('type', '!=', $type);
            }
        }

        return $gone;
    }

    /** @param  Collection<int, \App\Models\Resource>  $gone */
    private function mark(Provider $provider, Collection $gone): int
    {
        foreach ($gone as $resource) {
            $this->line(__('reconcile.gone', [
                'key' => $provider->key, 'name' => $resource->name, 'type' => $resource->type,
                'date' => $resource->last_seen_at->format('Y-m-d H:i'),
            ]));
        }

        if ($this->option('dry-run')) {
            return $gone->count();
        }

        // Checked again by the database: a resource seen since it was read is not gone.
        $decommissioned = $provider->resources()
            ->whereKey($gone->pluck('id')->all())
            ->whereNull('decommissioned_at')
            ->where('last_seen_at', '<', $provider->last_collected_at->copy()->subMinutes(self::MARGIN_MINUTES))
            ->update(['decommissioned_at' => DB::raw('last_seen_at')]);

        // A query update skips the model events that drop the dashboard figures.
        CostFigures::forget();

        return $decommissioned;
    }

    /**
     * Also logged: nobody reads the output of a scheduled command.
     *
     * @param  array<string, string|int>  $details
     */
    private function objection(string $message, array $details): void
    {
        $this->warn(__($message, $details));
        Log::warning('iacman:reconcile-gone: circuit breaker, resources left active', $details);
    }
}
