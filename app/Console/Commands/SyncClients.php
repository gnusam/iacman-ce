<?php

namespace App\Console\Commands;

use App\Models\Client;
use IacMan\Contracts\ClientSource;
use IacMan\Data\DiscoveredClient;
use IacMan\Support\EnvInstanceResolver;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * iacman:sync-clients: refreshes the `clients` table from the ClientSource of every active
 * integration. Upsert by (source, external_id), and a client the source no longer returns
 * is set inactive, never deleted: resources may still be attached to it.
 *
 * Only the rows of a source are read or written, so the clients typed in the interface
 * (source `manual`) are never touched. A source is applied all or nothing: a failure while it
 * lists its clients stores nothing, otherwise a partial list would deactivate the rest.
 */
class SyncClients extends Command
{
    protected $signature = 'iacman:sync-clients
        {source? : Key of one source (default: every declared one)}';

    protected $description = 'Synchronise the clients of the declared client sources';

    public function handle(IntegrationRegistry $registry, EnvInstanceResolver $resolver): int
    {
        $sources = $registry->clientSources();

        if (($key = $this->argument('source')) !== null) {
            $sources = array_values(array_filter($sources, fn (ClientSource $source) => $source->key() === $key));

            if ($sources === []) {
                $this->error(__('clients.sync.unknown_source', ['key' => $key]));

                return self::FAILURE;
            }
        }

        if ($sources === []) {
            $this->line(__('clients.sync.none'));

            return self::SUCCESS;
        }

        $failures = 0;

        // The registry has already refused two sources with the same key, and the key `manual`.
        foreach ($sources as $source) {
            try {
                $counts = $this->sync($source);
                $this->info(__('clients.sync.done', ['key' => $source->key()] + $counts));
            } catch (\Throwable $error) {
                $failures++;
                $message = $this->scrub($error->getMessage(), $registry, $resolver);
                $this->error(__('clients.sync.failed', ['key' => $source->key(), 'message' => $message]));
                // Also logged: nobody reads the output of a scheduled command. The scrubbed message
                // only, never the exception, whose message and trace may quote a secret.
                Log::error('iacman:sync-clients: sync failed, nothing was stored', ['source' => $source->key(), 'message' => $message]);
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{synced: int, deactivated: int} */
    private function sync(ClientSource $source): array
    {
        $key = $source->key();
        $found = [];

        // Listed in full before anything is written: a generator that fails halfway stores nothing.
        foreach ($source->clients() as $item) {
            if (! $item instanceof DiscoveredClient) {
                throw new \UnexpectedValueException('A client source must return DiscoveredClient objects, got '.get_debug_type($item).'.');
            }
            if (trim($item->externalId) === '') {
                throw new \UnexpectedValueException(__('clients.sync.empty_id'));
            }
            $found[$item->externalId] = $item;
        }

        $now = now();

        return DB::transaction(function () use ($key, $found, $now): array {
            foreach ($found as $item) {
                Client::updateOrCreate(
                    ['source' => $key, 'external_id' => $item->externalId],
                    [
                        'name' => $item->name,
                        'active' => $item->active,
                        'email' => $item->email,
                        'phone' => $item->phone,
                        'address' => $item->address,
                        'zip' => $item->zip,
                        'city' => $item->city,
                        'registration_number' => $item->registrationNumber,
                        'last_synced_at' => $now,
                    ],
                );
            }

            // external_id is compared in PHP, in chunks: a source may hold more ids than a query takes.
            $absent = Client::where('source', $key)->where('active', true)->pluck('external_id')
                ->reject(fn (string $id): bool => isset($found[$id]))
                ->values();

            foreach ($absent->chunk(1000) as $ids) {
                Client::where('source', $key)->whereIn('external_id', $ids->all())->update(['active' => false]);
            }

            return ['synced' => count($found), 'deactivated' => $absent->count()];
        });
    }

    /** The message of a source may quote the request that failed: never print a secret of an instance. */
    private function scrub(string $message, IntegrationRegistry $registry, EnvInstanceResolver $resolver): string
    {
        foreach ($registry->active() as $integration) {
            foreach ($resolver->resolve($integration) as $instance) {
                foreach ($integration->envFields() as $field) {
                    $value = $field->secret ? $instance->get($field->name) : null;

                    if ($value !== null && strlen($value) >= 4) {
                        $message = str_replace($value, '***', $message);
                    }
                }
            }
        }

        return $message;
    }
}
