<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shipping_pickups')) {
            return;
        }

        Schema::create('shipping_pickups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('mode', 20)->default('production');
            $table->string('status', 24)->default('quoted'); // quoted, scheduled, cancelled
            $table->string('easypost_pickup_id', 80)->nullable();
            $table->string('easypost_batch_id', 80)->nullable();
            $table->string('carrier', 60)->nullable();
            $table->string('service', 120)->nullable();
            $table->string('rate_id', 80)->nullable();
            $table->decimal('rate_amount', 12, 4)->nullable();
            $table->string('currency', 8)->default('USD');
            $table->string('confirmation', 120)->nullable();
            $table->timestamp('min_datetime')->nullable();
            $table->timestamp('max_datetime')->nullable();
            $table->string('instructions', 500)->nullable();
            $table->boolean('is_account_address')->default(false);
            $table->json('address')->nullable();
            $table->json('shipment_ids')->nullable();
            $table->json('pickup_rates')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'status'], 'shipping_pickups_store_status_idx');
            $table->index(['store_id', 'created_at'], 'shipping_pickups_store_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipping_pickups');
    }
};
