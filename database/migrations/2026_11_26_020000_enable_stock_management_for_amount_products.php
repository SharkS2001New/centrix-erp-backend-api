<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('products')
            ->where('sell_by_amount', true)
            ->update(['manage_stock' => true]);
    }

    public function down(): void
    {
        DB::table('products')
            ->where('sell_by_amount', true)
            ->update(['manage_stock' => false]);
    }
};
