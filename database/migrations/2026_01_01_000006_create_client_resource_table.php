<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Pivot of Resource::clients() and Client::resources(). */
    public function up(): void
    {
        Schema::create('client_resource', function (Blueprint $table) {
            $table->foreignId('resource_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();

            $table->primary(['resource_id', 'client_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_resource');
    }
};
