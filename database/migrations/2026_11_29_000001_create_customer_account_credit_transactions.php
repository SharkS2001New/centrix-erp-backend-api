<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('customer_invoice_payments', 'is_account_credit_application')) {
            Schema::table('customer_invoice_payments', function (Blueprint $table) {
                $table->boolean('is_account_credit_application')->default(false);
            });
        }
        if (! Schema::hasColumn('customer_invoice_payments', 'account_credit_transaction_id')) {
            Schema::table('customer_invoice_payments', function (Blueprint $table) {
                $table->unsignedBigInteger('account_credit_transaction_id')->nullable();
            });
        }

        if (! Schema::hasTable('customer_account_credit_transactions')) {
            Schema::create('customer_account_credit_transactions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->unsignedInteger('customer_num');
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->unsignedBigInteger('sale_id')->nullable();
                $table->unsignedBigInteger('source_transaction_id')->nullable();
                $table->string('transaction_type', 20);
                $table->decimal('amount', 12, 2);
                $table->unsignedBigInteger('payment_method_id')->nullable();
                $table->string('reference_number', 120)->nullable();
                $table->date('transaction_date');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(
                    ['organization_id', 'customer_num', 'transaction_type', 'transaction_date'],
                    'cust_acct_credit_customer_type_date_idx',
                );
                $table->index('source_transaction_id', 'cust_acct_credit_source_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_account_credit_transactions');

        foreach (['is_account_credit_application', 'account_credit_transaction_id'] as $column) {
            if (Schema::hasColumn('customer_invoice_payments', $column)) {
                Schema::table('customer_invoice_payments', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
