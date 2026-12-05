<?php

use App\Domain\Sales\OperationalWeek;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'basket_week_key')) {
                $table->string('basket_week_key', 10)->nullable()->after('basket_number');
            }
        });

        if (Schema::hasTable('business_profile')) {
            DB::table('business_profile')->update(['timezone' => 'America/New_York']);
            $tz = (string) (DB::table('business_profile')->value('timezone') ?: 'America/New_York');
        } else {
            $tz = 'America/New_York';
        }
        $dbTz = (string) config('app.timezone', 'UTC');

        DB::table('orders')
            ->whereNull('basket_week_key')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($tz, $dbTz) {
                foreach ($rows as $row) {
                    $dt = $row->created_at
                        ? CarbonImmutable::parse((string) $row->created_at, $dbTz)
                        : CarbonImmutable::now($dbTz);
                    $week = OperationalWeek::forDate($dt, $tz);
                    DB::table('orders')
                        ->where('id', $row->id)
                        ->update(['basket_week_key' => $week['week_key']]);
                }
            });

        $existingIndexes = collect(DB::select('SHOW INDEX FROM orders'))->pluck('Key_name')->unique()->all();

        Schema::table('orders', function (Blueprint $table) use ($existingIndexes) {
            if (! in_array('uq_basket_store_week_number', $existingIndexes, true)) {
                $table->unique(['store_id', 'basket_week_key', 'basket_number'], 'uq_basket_store_week_number');
            }
            if (in_array('uq_basket_store_number', $existingIndexes, true)) {
                $table->dropUnique('uq_basket_store_number');
            }
            if (! in_array('orders_store_kind_created_idx', $existingIndexes, true)) {
                $table->index(['store_id', 'order_kind', 'created_at'], 'orders_store_kind_created_idx');
            }
        });
    }

    public function down(): void
    {
        $existingIndexes = collect(DB::select('SHOW INDEX FROM orders'))->pluck('Key_name')->unique()->all();

        Schema::table('orders', function (Blueprint $table) use ($existingIndexes) {
            if (in_array('orders_store_kind_created_idx', $existingIndexes, true)) {
                $table->dropIndex('orders_store_kind_created_idx');
            }
            if (! in_array('uq_basket_store_number', $existingIndexes, true)) {
                $table->unique(['store_id', 'basket_number'], 'uq_basket_store_number');
            }
            if (in_array('uq_basket_store_week_number', $existingIndexes, true)) {
                $table->dropUnique('uq_basket_store_week_number');
            }
            if (Schema::hasColumn('orders', 'basket_week_key')) {
                $table->dropColumn('basket_week_key');
            }
        });
    }
};
