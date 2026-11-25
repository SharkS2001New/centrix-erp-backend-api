<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->float('unit_price')->nullable()->change();
        });

        DB::table('products')
            ->where('sell_by_amount', true)
            ->update([
                'unit_price' => null,
                'last_selling_price' => null,
            ]);
    }

    public function down(): void
    {
        $amountProducts = DB::table('products')
            ->join('uoms', 'uoms.id', '=', 'products.unit_id')
            ->where('products.sell_by_amount', true)
            ->where('products.sell_by_amount_quantity', '>', 0)
            ->where('products.sell_by_amount_price', '>', 0)
            ->select([
                'products.product_code',
                'products.sell_by_amount_quantity',
                'products.sell_by_amount_price',
                'uoms.conversion_factor',
            ])
            ->get();

        foreach ($amountProducts as $product) {
            $price = ((float) $product->sell_by_amount_price / (float) $product->sell_by_amount_quantity)
                * (float) $product->conversion_factor;
            DB::table('products')
                ->where('product_code', $product->product_code)
                ->update([
                    'unit_price' => round($price, 4),
                    'last_selling_price' => round($price, 4),
                ]);
        }

        DB::table('products')->whereNull('unit_price')->update(['unit_price' => 0]);

        Schema::table('products', function (Blueprint $table): void {
            $table->float('unit_price')->nullable(false)->change();
        });
    }
};
