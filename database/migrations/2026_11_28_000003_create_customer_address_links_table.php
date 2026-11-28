<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_address_links', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->char('token_hash', 64)->unique('uq_customer_address_links_hash');
            $table->string('status', 20)->default('active');
            $table->dateTime('expires_at', 6);
            $table->dateTime('used_at', 6)->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();

            $table->index(['store_id', 'customer_id'], 'idx_customer_address_links_customer');
            $table->foreign(['store_id'], 'fk_customer_address_links_store')->references(['id'])->on('stores')->onDelete('cascade');
            $table->foreign(['customer_id'], 'fk_customer_address_links_customer')->references(['id'])->on('customers')->onDelete('cascade');
            $table->foreign(['created_by_user_id'], 'fk_customer_address_links_user')->references(['id'])->on('users')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_address_links');
    }
};
