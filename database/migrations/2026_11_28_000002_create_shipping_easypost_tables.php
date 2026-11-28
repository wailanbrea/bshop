<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipping_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->unique('uq_shipping_settings_store');
            $table->string('provider', 30)->default('easypost');
            $table->string('mode', 20)->default('test');
            $table->text('test_api_key_encrypted')->nullable();
            $table->text('production_api_key_encrypted')->nullable();
            $table->text('webhook_secret_encrypted')->nullable();
            $table->string('label_format', 16)->default('PDF');
            $table->string('label_size', 16)->default('4x6');
            $table->json('default_from_address')->nullable();
            $table->json('package_presets')->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->foreign(['store_id'], 'fk_shipping_settings_store')->references(['id'])->on('stores')->onDelete('cascade');
        });

        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->string('provider', 30)->default('easypost');
            $table->string('mode', 20)->default('test');
            $table->string('status', 24)->default('quoted');
            $table->string('easypost_shipment_id', 100)->nullable();
            $table->string('easypost_tracker_id', 100)->nullable();
            $table->string('carrier', 80)->nullable();
            $table->string('service', 120)->nullable();
            $table->string('rate_id', 100)->nullable();
            $table->decimal('rate_amount', 19, 4)->nullable();
            $table->char('currency', 3)->default('USD');
            $table->string('tracking_code', 120)->nullable();
            $table->string('tracking_status', 40)->nullable();
            $table->string('tracker_public_url', 500)->nullable();
            $table->string('label_url', 1000)->nullable();
            $table->string('label_format', 16)->default('PDF');
            $table->string('refund_status', 40)->nullable();
            $table->json('from_address')->nullable();
            $table->json('to_address')->nullable();
            $table->json('parcel')->nullable();
            $table->json('rates_snapshot')->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('purchased_at', 6)->nullable();
            $table->dateTime('voided_at', 6)->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();

            $table->index(['store_id', 'created_at'], 'idx_shipments_store_created');
            $table->index(['order_id'], 'idx_shipments_order');
            $table->index(['customer_id'], 'idx_shipments_customer');
            $table->index(['easypost_shipment_id'], 'idx_shipments_ep_id');
            $table->index(['tracking_code'], 'idx_shipments_tracking');

            $table->foreign(['store_id'], 'fk_shipments_store')->references(['id'])->on('stores')->onDelete('cascade');
            $table->foreign(['order_id'], 'fk_shipments_order')->references(['id'])->on('orders')->onDelete('set null');
            $table->foreign(['customer_id'], 'fk_shipments_customer')->references(['id'])->on('customers')->onDelete('set null');
            $table->foreign(['created_by_user_id'], 'fk_shipments_user')->references(['id'])->on('users')->onDelete('set null');
        });

        Schema::create('shipment_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shipment_id')->nullable();
            $table->string('provider', 30)->default('easypost');
            $table->string('event_id', 120)->unique('uq_shipment_events_event_id');
            $table->string('event_type', 100);
            $table->string('tracking_code', 120)->nullable();
            $table->string('status', 60)->nullable();
            $table->json('payload')->nullable();
            $table->dateTime('received_at', 6)->nullable();

            $table->index(['tracking_code'], 'idx_shipment_events_tracking');
            $table->foreign(['shipment_id'], 'fk_shipment_events_shipment')->references(['id'])->on('shipments')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_events');
        Schema::dropIfExists('shipments');
        Schema::dropIfExists('shipping_settings');
    }
};
