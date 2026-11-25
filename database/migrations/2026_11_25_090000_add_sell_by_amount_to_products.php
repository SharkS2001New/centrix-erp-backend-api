<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('products', 'sell_by_amount')) {
            return;
        }

        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('sell_by_amount')->default(false)->after('sell_on_retail');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('products', 'sell_by_amount')) {
            return;
        }

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('sell_by_amount');
        });
    }
};
