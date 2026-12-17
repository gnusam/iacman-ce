<?php

namespace App\Console\Commands;

use App\Models\Resource;
use App\Models\Server;
use Illuminate\Console\Command;

/**
 * iacman:link-servers: one logical server per machine the providers returned. An active
 * machine (cloud server, VPS, dedicated server) that no server covers yet gets the server
 * named after it, created when missing, and is attached to it.
 *
 * A server that exists is never modified: its name may be shared by several machines, and
 * everything else about it may have been typed by hand.
 */
class LinkServers extends Command
{
    protected $signature = 'iacman:link-servers';

    protected $description = 'Create a logical server for each discovered machine that has none';

    private const MACHINE_TYPES = ['cloud_server', 'vps', 'dedicated'];

    public function handle(): int
    {
        $created = 0;
        $linked = 0;

        $machines = Resource::whereIn('type', self::MACHINE_TYPES)
            ->whereNull('decommissioned_at')
            ->whereDoesntHave('servers')
            ->orderBy('id')
            ->get();

        foreach ($machines as $machine) {
            $name = trim($machine->name);

            $server = Server::firstOrCreate(['name' => $name], ['hostname' => $name]);
            $machine->servers()->syncWithoutDetaching([$server->id]);

            $created += $server->wasRecentlyCreated ? 1 : 0;
            $linked++;
        }

        $this->info(__('link.done', ['created' => $created, 'linked' => $linked]));

        return self::SUCCESS;
    }
}
