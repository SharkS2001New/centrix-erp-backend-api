<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        Schema::table('products', function (Blueprint $table): void {
            if (! Schema::hasColumn('products', 'sell_by_amount_measurement')) {
                $table->string('sell_by_amount_measurement', 20)->default('quantity');
            }
            if (! Schema::hasColumn('products', 'sell_by_amount_width')) {
                $table->decimal('sell_by_amount_width', 18, 4)->nullable();
            }
            if (! Schema::hasColumn('products', 'sell_by_amount_height')) {
                $table->decimal('sell_by_amount_height', 18, 4)->nullable();
            }
            if (! Schema::hasColumn('products', 'sell_by_amount_dimension_unit')) {
                $table->string('sell_by_amount_dimension_unit', 8)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        Schema::table('products', function (Blueprint $table): void {
            foreach ([
                'sell_by_amount_dimension_unit',
                'sell_by_amount_height',
                'sell_by_amount_width',
                'sell_by_amount_measurement',
            ] as $column) {
                if (Schema::hasColumn('products', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
