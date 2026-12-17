<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Only one command at a time writes what the providers returned: without it, a resource seen
 * again by iacman:collect could keep the decommissioned date iacman:reconcile-gone is setting.
 *
 * It is a PostgreSQL advisory lock held by a session of its own. PostgreSQL drops it with the
 * session, so a process that is killed never leaves it behind and it needs no expiry, which a
 * long collection would outlive. A cache lock has neither property, and the file store is not
 * even shared between the web and scheduler containers. The connection is not the default one
 * because Laravel silently reconnects that one, and the lock would be lost without a word.
 */
final class InventoryLock
{
    private const NAME = 'iacman:inventory';

    private ?Connection $session = null;

    /** Waits at most $seconds for the holder to finish; false when it did not. */
    public function acquire(int $seconds = 0): bool
    {
        $deadline = microtime(true) + $seconds;
        $name = 'inventory-lock-'.spl_object_id($this);
        // The copied settings carry the name of the default connection, which release() would close.
        $this->session = DB::connectUsing($name, ['name' => $name] + DB::connection()->getConfig(), force: true);

        // A machine that vanishes closes nothing: have PostgreSQL notice within a minute.
        $this->session->select("select set_config('tcp_keepalives_idle', '30', false), set_config('tcp_keepalives_interval', '10', false), set_config('tcp_keepalives_count', '3', false)");

        while (! $this->session->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', [self::NAME])) {
            if (microtime(true) >= $deadline) {
                $this->release();

                return false;
            }

            usleep(250_000);
        }

        return true;
    }

    /** Closing the session is what frees the lock; unlocking first makes it immediate. */
    public function release(): void
    {
        if ($this->session === null) {
            return;
        }

        rescue(fn () => $this->session->select('select pg_advisory_unlock_all()'), report: false);
        DB::purge($this->session->getName());
        $this->session = null;
    }
}
