<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Pivot of Resource::servers() and Server::resources(). */
    public function up(): void
    {
        Schema::create('resource_server', function (Blueprint $table) {
            $table->foreignId('resource_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();

            $table->primary(['resource_id', 'server_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resource_server');
    }
};
