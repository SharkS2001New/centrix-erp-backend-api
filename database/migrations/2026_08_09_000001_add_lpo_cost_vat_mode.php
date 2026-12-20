<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lpo_mst') && ! Schema::hasColumn('lpo_mst', 'cost_price_includes_vat')) {
            Schema::table('lpo_mst', function (Blueprint $table) {
                $table->boolean('cost_price_includes_vat')->default(true)->after('vat_amount');
            });
        }

        if (Schema::hasTable('lpo_txn') && ! Schema::hasColumn('lpo_txn', 'vat_rate')) {
            Schema::table('lpo_txn', function (Blueprint $table) {
                $table->decimal('vat_rate', 8, 4)->nullable()->after('cost_price');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('lpo_mst') && Schema::hasColumn('lpo_mst', 'cost_price_includes_vat')) {
            Schema::table('lpo_mst', function (Blueprint $table) {
                $table->dropColumn('cost_price_includes_vat');
            });
        }

        if (Schema::hasTable('lpo_txn') && Schema::hasColumn('lpo_txn', 'vat_rate')) {
            Schema::table('lpo_txn', function (Blueprint $table) {
                $table->dropColumn('vat_rate');
            });
        }
    }
};
