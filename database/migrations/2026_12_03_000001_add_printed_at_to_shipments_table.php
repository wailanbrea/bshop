<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            if (! Schema::hasColumn('shipments', 'printed_at')) {
                $table->timestamp('printed_at')->nullable()->after('purchased_at');
            }
            if (! Schema::hasColumn('shipments', 'print_count')) {
                $table->unsignedInteger('print_count')->default(0)->after('printed_at');
            }
            $table->index(['store_id', 'printed_at'], 'shipments_store_printed_idx');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropIndex('shipments_store_printed_idx');
            $table->dropColumn(['printed_at', 'print_count']);
        });
    }
};
