<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'service_components_used')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->json('service_components_used')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['sale_items', 'cart_lines'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'service_components_used')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn('service_components_used');
                });
            }
        }
    }
};
