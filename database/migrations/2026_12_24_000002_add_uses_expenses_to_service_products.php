<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $addedUsesExpensesColumn = false;
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'uses_expenses')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->boolean('uses_expenses')->default(false);
            });
            $addedUsesExpensesColumn = true;
        }

        if ($addedUsesExpensesColumn && Schema::hasColumn('products', 'is_service')) {
            DB::table('products')
                ->where('is_service', true)
                ->update(['uses_expenses' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'uses_expenses')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropColumn('uses_expenses');
            });
        }
    }
};
