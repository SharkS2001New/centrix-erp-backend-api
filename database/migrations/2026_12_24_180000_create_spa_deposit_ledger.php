<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spa_appointments', function (Blueprint $table) {
            $table->decimal('deposit_required_amount', 14, 2)->default(0);
        });

        Schema::create('spa_deposit_transactions', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id');
            $table->foreignId('appointment_id')->constrained('spa_appointments')->restrictOnDelete();
            $table->unsignedBigInteger('customer_num');
            $table->string('transaction_type', 20);
            $table->foreignId('source_transaction_id')
                ->nullable()
                ->constrained('spa_deposit_transactions')
                ->restrictOnDelete();
            $table->unsignedBigInteger('sale_id')->nullable();
            $table->unsignedBigInteger('sale_payment_id')->nullable();
            $table->unsignedBigInteger('account_credit_transaction_id')->nullable();
            $table->integer('payment_method_id')->nullable();
            $table->decimal('amount', 14, 2);
            $table->string('reference_number', 120)->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'idempotency_key'], 'spa_deposit_org_idempotency_uq');
            $table->index(['organization_id', 'customer_num', 'transaction_type'], 'spa_deposit_customer_type_idx');
            $table->index(['appointment_id', 'transaction_type'], 'spa_deposit_appointment_type_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spa_deposit_transactions');
        Schema::table('spa_appointments', function (Blueprint $table) {
            $table->dropColumn('deposit_required_amount');
        });
    }
};
