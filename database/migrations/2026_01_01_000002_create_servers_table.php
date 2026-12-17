<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A logical server: one machine, whatever number of resources (VPS, IPs, volumes) back it. */
    public function up(): void
    {
        Schema::create('servers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('hostname')->nullable();
            $table->string('os')->nullable();
            $table->string('reverse_dns')->nullable();
            $table->string('service_type')->nullable();
            $table->text('ports_services')->nullable();
            $table->string('lifecycle')->default('active');
            $table->date('decommission_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servers');
    }
};
