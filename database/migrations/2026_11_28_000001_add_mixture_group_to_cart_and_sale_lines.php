<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (! Schema::hasColumn($tableName, 'mixture_group_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->string('mixture_group_id', 36)->nullable();
                    $table->string('mixture_group_label', 500)->nullable();
                    $table->index(['mixture_group_id']);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['sale_items', 'cart_lines'] as $tableName) {
            if (Schema::hasColumn($tableName, 'mixture_group_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropIndex(['mixture_group_id']);
                    $table->dropColumn(['mixture_group_id', 'mixture_group_label']);
                });
            }
        }
    }
};
