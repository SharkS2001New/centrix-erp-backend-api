<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('retail_package_settings')
            && ! Schema::hasColumn('retail_package_settings', 'enable_retail_package_quantity_selection')) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->boolean('enable_retail_package_quantity_selection')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('retail_package_settings')
            && Schema::hasColumn('retail_package_settings', 'enable_retail_package_quantity_selection')) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->dropColumn('enable_retail_package_quantity_selection');
            });
        }
    }
};
