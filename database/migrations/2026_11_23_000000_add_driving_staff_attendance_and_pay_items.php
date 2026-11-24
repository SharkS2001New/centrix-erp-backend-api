<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driving_staff_attendance', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id')->nullable();
            $table->unsignedBigInteger('staff_id');
            $table->date('work_date');
            $table->string('status', 20)->default('present');
            $table->decimal('hours_worked', 5, 2)->nullable();
            $table->decimal('overtime_hours', 5, 2)->default(0);
            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();

            $table->unique(['staff_id', 'work_date'], 'drv_attendance_staff_day_uq');
            $table->index(['organization_id', 'branch_id', 'work_date'], 'drv_attendance_org_branch_day_idx');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
            $table->foreign('staff_id')->references('id')->on('driving_staff')->cascadeOnDelete();
        });

        Schema::create('driving_staff_pay_items', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id')->nullable();
            $table->unsignedBigInteger('staff_id');
            $table->date('period');
            $table->string('type', 20);
            $table->decimal('amount', 12, 2);
            $table->decimal('hours', 5, 2)->nullable();
            $table->string('description', 200)->nullable();
            $table->unsignedBigInteger('payroll_line_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'period'], 'drv_pay_items_org_period_idx');
            $table->index(['staff_id', 'period'], 'drv_pay_items_staff_period_idx');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
            $table->foreign('staff_id')->references('id')->on('driving_staff')->cascadeOnDelete();
            $table->foreign('payroll_line_id')->references('id')->on('driving_payroll_lines')->nullOnDelete();
        });

        Schema::table('driving_payroll_lines', function (Blueprint $table) {
            if (! Schema::hasColumn('driving_payroll_lines', 'overtime_pay')) {
                $table->decimal('overtime_pay', 12, 2)->default(0)->after('monthly_allowance');
            }
            if (! Schema::hasColumn('driving_payroll_lines', 'commissions')) {
                $table->decimal('commissions', 12, 2)->default(0)->after('overtime_pay');
            }
            if (! Schema::hasColumn('driving_payroll_lines', 'cash_advance')) {
                $table->decimal('cash_advance', 12, 2)->default(0)->after('paye');
            }
        });
    }

    public function down(): void
    {
        Schema::table('driving_payroll_lines', function (Blueprint $table) {
            foreach (['cash_advance', 'commissions', 'overtime_pay'] as $column) {
                if (Schema::hasColumn('driving_payroll_lines', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::dropIfExists('driving_staff_pay_items');
        Schema::dropIfExists('driving_staff_attendance');
    }
};
