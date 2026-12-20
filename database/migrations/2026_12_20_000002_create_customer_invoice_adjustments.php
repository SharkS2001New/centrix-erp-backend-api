<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            if (! Schema::hasColumn('customers', 'discount_used_this_cycle')) {
                $table->boolean('discount_used_this_cycle')->default(false);
            }
        });

        if (Schema::hasTable('customer_invoice_adjustments')) {
            return;
        }

        Schema::create('customer_invoice_adjustments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_invoice_id');
            $table->integer('organization_id');
            $table->integer('customer_num');
            $table->integer('branch_id')->nullable();
            $table->enum('adjustment_type', ['balance_adjustment', 'discount']);
            $table->decimal('amount', 12, 2);
            $table->date('adjustment_date');
            $table->string('description', 200);
            $table->integer('created_by')->nullable();
            $table->timestamps();

            $table->foreign('customer_invoice_id')
                ->references('id')
                ->on('customer_invoices')
                ->cascadeOnDelete();
            $table->index(
                ['organization_id', 'customer_num', 'adjustment_date'],
                'cust_inv_adj_customer_date_idx',
            );
            $table->index(
                ['customer_invoice_id', 'adjustment_date'],
                'cust_inv_adj_invoice_date_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_invoice_adjustments');

        if (Schema::hasColumn('customers', 'discount_used_this_cycle')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropColumn('discount_used_this_cycle');
            });
        }
    }
};
