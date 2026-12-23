<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_laborer_loans')) {
            Schema::create('service_laborer_loans', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('organization_id');
                $table->unsignedInteger('branch_id');
                $table->unsignedBigInteger('service_laborer_id');
                $table->date('issued_on');
                $table->decimal('amount', 15, 2);
                $table->decimal('balance', 15, 2);
                $table->unsignedInteger('payment_method_id');
                $table->string('payment_method_name', 120)->nullable();
                $table->string('note', 200)->nullable();
                $table->string('status', 20)->default('open');
                $table->unsignedInteger('recorded_by');
                $table->timestamps();
                $table->index(
                    ['organization_id', 'service_laborer_id', 'status'],
                    'service_laborer_loans_status_idx',
                );
            });
        }

        if (! Schema::hasTable('service_laborer_loan_repayments')) {
            Schema::create('service_laborer_loan_repayments', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('organization_id');
                $table->unsignedInteger('branch_id');
                $table->unsignedBigInteger('service_laborer_id');
                $table->unsignedBigInteger('loan_id');
                $table->date('repaid_on');
                $table->decimal('amount', 15, 2);
                $table->unsignedInteger('payment_method_id')->nullable();
                $table->string('payment_method_name', 120)->nullable();
                $table->string('note', 200)->nullable();
                $table->unsignedInteger('recorded_by');
                $table->timestamps();
                $table->index(
                    ['organization_id', 'service_laborer_id', 'repaid_on'],
                    'service_laborer_loan_repayments_date_idx',
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('service_laborer_loan_repayments');
        Schema::dropIfExists('service_laborer_loans');
    }
};
