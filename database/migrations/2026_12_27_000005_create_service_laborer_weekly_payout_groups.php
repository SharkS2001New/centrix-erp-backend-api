<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_laborer_weekly_payout_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('organization_id');
            $table->unsignedInteger('branch_id');
            $table->date('week_start');
            $table->date('paid_on');
            $table->decimal('amount', 15, 2);
            $table->unsignedInteger('expense_group_id');
            $table->unsignedInteger('payment_method_id');
            $table->string('payment_method_name', 100)->nullable();
            $table->unsignedInteger('expense_id')->nullable()->unique('service_laborer_weekly_expense_unique');
            $table->unsignedBigInteger('action_request_id')->nullable()->unique('service_laborer_weekly_request_unique');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('recorded_by');
            $table->timestamps();
            $table->index(
                ['organization_id', 'branch_id', 'week_start', 'status'],
                'service_laborer_weekly_group_idx',
            );
        });

        Schema::table('service_laborer_payouts', function (Blueprint $table): void {
            $table->unsignedBigInteger('weekly_payout_group_id')
                ->nullable()
                ->after('payment_method_id');
            $table->index('weekly_payout_group_id', 'service_laborer_payout_group_idx');
        });
    }

    public function down(): void
    {
        Schema::table('service_laborer_payouts', function (Blueprint $table): void {
            $table->dropIndex('service_laborer_payout_group_idx');
            $table->dropColumn('weekly_payout_group_id');
        });

        Schema::dropIfExists('service_laborer_weekly_payout_groups');
    }
};
