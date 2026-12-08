<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'price_basis')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->string('price_basis', 20)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'price_basis')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn('price_basis');
                });
            }
        }
    }
};
