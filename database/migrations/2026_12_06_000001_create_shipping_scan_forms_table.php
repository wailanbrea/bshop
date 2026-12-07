<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shipping_scan_forms')) {
            Schema::create('shipping_scan_forms', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->string('mode', 20)->default('test'); // test | production
                $table->string('carrier', 40)->default('USPS');
                $table->string('easypost_scan_form_id', 64)->nullable()->index();
                $table->string('easypost_batch_id', 64)->nullable();
                $table->string('status', 30)->default('creating'); // creating | created | failed
                $table->text('form_url')->nullable();
                $table->string('form_file_type', 60)->nullable();
                $table->text('message')->nullable();
                $table->json('shipment_ids')->nullable();
                $table->json('tracking_codes')->nullable();
                $table->unsignedInteger('shipments_count')->default(0);
                $table->json('address')->nullable();
                $table->timestamps();

                $table->index(['store_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('shipping_scan_forms');
    }
};
