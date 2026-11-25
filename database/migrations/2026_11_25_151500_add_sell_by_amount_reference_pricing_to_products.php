<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'sell_by_amount_quantity')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->decimal('sell_by_amount_quantity', 18, 4)
                    ->nullable()
                    ->after('sell_by_amount');
            });
        }

        if (! Schema::hasColumn('products', 'sell_by_amount_price')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->decimal('sell_by_amount_price', 12, 2)
                    ->nullable()
                    ->after('sell_by_amount_quantity');
            });
        }
    }

    public function down(): void
    {
        $columns = array_values(array_filter(
            ['sell_by_amount_price', 'sell_by_amount_quantity'],
            fn (string $column): bool => Schema::hasColumn('products', $column),
        ));

        if ($columns !== []) {
            Schema::table('products', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }
};
