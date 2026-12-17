<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What a provider hosts or bills, refreshed by upsert on (provider_id, external_id). */
    public function up(): void
    {
        Schema::create('resources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained()->cascadeOnDelete();
            $table->foreignId('hosted_on_server_id')->nullable()->constrained('servers')->nullOnDelete();
            $table->string('external_id');
            $table->string('type')->index();
            $table->string('name')->nullable();
            $table->string('status')->nullable();
            $table->string('region')->nullable();
            $table->string('ipv4')->nullable();
            $table->string('ipv6')->nullable();
            $table->jsonb('specs')->nullable();
            $table->decimal('monthly_cost', 10, 2)->nullable();
            $table->string('currency', 3)->default('EUR');
            $table->jsonb('raw')->nullable();
            $table->string('cost_source')->nullable();
            $table->string('cost_exemption')->nullable()->index();
            $table->timestamp('cost_observed_at')->nullable();
            $table->date('cost_period_end')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('decommissioned_at')->nullable();
            $table->timestamps();

            $table->unique(['provider_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resources');
    }
};
