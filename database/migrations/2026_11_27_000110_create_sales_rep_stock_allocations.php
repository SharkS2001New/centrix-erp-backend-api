<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_rep_stock_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->index();
            $table->unsignedBigInteger('branch_id');
            $table->string('product_code', 100);
            $table->string('stock_location', 10);
            $table->unsignedBigInteger('user_id');
            $table->decimal('remaining_quantity', 14, 3)->default(0);
            $table->timestamps();
            $table->unique(
                ['branch_id', 'product_code', 'stock_location', 'user_id'],
                'sales_rep_stock_allocations_owner_unique',
            );
            $table->index(['organization_id', 'branch_id', 'product_code', 'stock_location'], 'sales_rep_stock_allocations_stock_idx');
        });

        Schema::create('sales_rep_stock_allocation_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('allocation_id')->index();
            $table->unsignedBigInteger('organization_id')->index();
            $table->unsignedBigInteger('branch_id');
            $table->string('product_code', 100);
            $table->string('stock_location', 10);
            $table->unsignedBigInteger('user_id');
            $table->string('movement_type', 24);
            $table->decimal('quantity_change', 14, 3);
            $table->unsignedBigInteger('sale_id')->nullable()->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['branch_id', 'product_code', 'stock_location', 'user_id'], 'sales_rep_stock_movement_stock_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_rep_stock_allocation_movements');
        Schema::dropIfExists('sales_rep_stock_allocations');
    }
};
