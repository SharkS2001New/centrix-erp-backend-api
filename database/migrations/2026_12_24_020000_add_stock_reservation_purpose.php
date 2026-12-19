<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_reservations')
            && ! Schema::hasColumn('stock_reservations', 'reservation_purpose')) {
            Schema::table('stock_reservations', function (Blueprint $table): void {
                $table->string('reservation_purpose', 32)->nullable()->after('expires_at');
                $table->index(
                    ['sale_id', 'reservation_purpose', 'product_code'],
                    'stock_reservations_sale_purpose_product',
                );
            });
        }
    }

    public function down(): void
    {
        // Retain the additive purpose column to avoid rewriting or losing reservation history.
    }
};
