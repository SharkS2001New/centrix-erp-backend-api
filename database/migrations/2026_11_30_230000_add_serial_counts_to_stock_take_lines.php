<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_take_lines')
            && ! Schema::hasColumn('stock_take_lines', 'counted_serial_unit_ids')) {
            Schema::table('stock_take_lines', function (Blueprint $table) {
                $table->json('counted_serial_unit_ids')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('stock_take_lines')
            && Schema::hasColumn('stock_take_lines', 'counted_serial_unit_ids')) {
            Schema::table('stock_take_lines', function (Blueprint $table) {
                $table->dropColumn('counted_serial_unit_ids');
            });
        }
    }
};
