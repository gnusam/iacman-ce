<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Turns off PostgreSQL's JIT compilation for this database. The planner costs list queries
 * with nested `exists` above the default `jit_above_cost`, so it compiles them first and the
 * compilation takes far longer than the execution; a few thousand rows never need it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // A database-level setting: it applies to the sessions opened after the migration.
        DB::statement(sprintf('ALTER DATABASE "%s" SET jit = off', DB::getDatabaseName()));
        DB::statement('SET jit = off');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(sprintf('ALTER DATABASE "%s" RESET jit', DB::getDatabaseName()));
    }
};
