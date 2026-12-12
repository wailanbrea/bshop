<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zelle_pilot_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->timestamp('created_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
        });
        Schema::create('zelle_pilot_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('zelle_pilot_devices');
            $table->string('event_id', 40);
            $table->text('payer');
            $table->unsignedInteger('cents');
            $table->char('fingerprint', 64);
            $table->boolean('possible_duplicate');
            $table->timestamp('created_at');
            $table->unique(['device_id', 'event_id']);
            $table->index(['fingerprint', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zelle_pilot_events');
        Schema::dropIfExists('zelle_pilot_devices');
    }
};
