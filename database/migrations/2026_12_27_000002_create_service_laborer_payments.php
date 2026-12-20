<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_laborer_earnings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('organization_id');
            $table->unsignedInteger('branch_id');
            $table->unsignedBigInteger('service_laborer_id');
            $table->date('work_date');
            $table->decimal('amount', 15, 2);
            $table->string('description', 200)->nullable();
            $table->unsignedInteger('recorded_by');
            $table->timestamps();
            $table->index(
                ['organization_id', 'branch_id', 'service_laborer_id', 'work_date'],
                'service_laborer_earnings_week_idx',
            );
        });

        Schema::create('service_laborer_payouts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('organization_id');
            $table->unsignedInteger('branch_id');
            $table->unsignedBigInteger('service_laborer_id');
            $table->date('week_start');
            $table->date('paid_on');
            $table->decimal('amount', 15, 2);
            $table->unsignedInteger('expense_group_id');
            $table->unsignedInteger('payment_method_id');
            $table->unsignedInteger('expense_id')->nullable()->unique('service_laborer_payout_expense_unique');
            $table->unsignedBigInteger('action_request_id')->nullable()->unique('service_laborer_payout_request_unique');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('recorded_by');
            $table->timestamps();
            $table->index(
                ['organization_id', 'branch_id', 'service_laborer_id', 'week_start', 'status'],
                'service_laborer_payout_week_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_laborer_payouts');
        Schema::dropIfExists('service_laborer_earnings');
    }
};
