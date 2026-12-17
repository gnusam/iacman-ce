<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One row per configured instance of an integration; `key` is the instance's provider key. */
    public function up(): void
    {
        Schema::create('providers', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('kind');
            $table->string('label');
            $table->string('account')->nullable();
            $table->boolean('billable')->default(true);
            $table->boolean('enabled')->default(true);
            $table->jsonb('config')->nullable();
            $table->timestamp('last_collected_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('providers');
    }
};
