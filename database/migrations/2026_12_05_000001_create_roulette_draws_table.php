<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roulette_draws')) {
            Schema::create('roulette_draws', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->string('mode', 30)->default('baskets'); // baskets | top_customers
                $table->string('period_type', 20)->default('week'); // week | prev_week | month | year | custom | all
                $table->string('period_label', 120)->nullable();
                $table->string('prize_type', 30)->default('full_basket'); // full_basket | coupon_amount | coupon_percent | custom
                $table->string('prize_title', 160);
                $table->decimal('prize_value', 14, 4)->nullable();
                $table->text('prize_description')->nullable();
                $table->string('winner_type', 20)->default('basket'); // basket | customer
                $table->unsignedBigInteger('winner_order_id')->nullable();
                $table->unsignedBigInteger('winner_customer_id')->nullable();
                $table->string('winner_label', 180);
                $table->decimal('winner_amount', 14, 4)->default(0);
                $table->json('winner_meta')->nullable();
                $table->unsignedInteger('participants_count')->default(0);
                $table->json('participants_snapshot')->nullable();
                $table->timestamp('drawn_at')->useCurrent();
                $table->timestamps();

                $table->index(['store_id', 'drawn_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('roulette_draws');
    }
};
