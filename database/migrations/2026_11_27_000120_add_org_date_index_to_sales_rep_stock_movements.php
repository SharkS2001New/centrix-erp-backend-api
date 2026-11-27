<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_rep_stock_allocation_movements', function (Blueprint $table) {
            $table->index(
                ['organization_id', 'created_at'],
                'sales_rep_stock_movement_org_created_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('sales_rep_stock_allocation_movements', function (Blueprint $table) {
            $table->dropIndex('sales_rep_stock_movement_org_created_idx');
        });
    }
};
