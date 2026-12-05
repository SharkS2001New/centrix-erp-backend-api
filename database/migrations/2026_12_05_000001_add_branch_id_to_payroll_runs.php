<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payroll_runs') || Schema::hasColumn('payroll_runs', 'branch_id')) {
            return;
        }

        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->unsignedInteger('branch_id')->nullable()->after('pay_period_id');
            $table->index(['branch_id', 'pay_period_id', 'status'], 'payroll_runs_branch_period_status_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payroll_runs') || ! Schema::hasColumn('payroll_runs', 'branch_id')) {
            return;
        }

        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropIndex('payroll_runs_branch_period_status_idx');
            $table->dropColumn('branch_id');
        });
    }
};
