<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('retail_package_settings')
            && ! Schema::hasColumn('retail_package_settings', 'sell_retail_packages_only')) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->boolean('sell_retail_packages_only')->default(false);
            });
        }

        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasTable($tableName)
                && ! Schema::hasColumn($tableName, 'retail_measure_level')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->string('retail_measure_level', 10)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('retail_package_settings', 'sell_retail_packages_only')) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->dropColumn('sell_retail_packages_only');
            });
        }

        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasColumn($tableName, 'retail_measure_level')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn('retail_measure_level');
                });
            }
        }
    }
};
