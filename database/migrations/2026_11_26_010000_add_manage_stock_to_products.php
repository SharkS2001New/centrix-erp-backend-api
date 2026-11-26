<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'manage_stock')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->boolean('manage_stock')->default(true)->after('sell_by_amount_price');
            });
        }

        DB::table('products')
            ->where('sell_by_amount', true)
            ->update(['manage_stock' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'manage_stock')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropColumn('manage_stock');
            });
        }
    }
};
