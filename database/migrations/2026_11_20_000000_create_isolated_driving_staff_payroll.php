<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driving_staff', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id')->nullable();
            $table->string('staff_number', 40);
            $table->string('full_name', 200);
            $table->string('phone', 45)->nullable();
            $table->string('email')->nullable();
            $table->string('job_title', 100)->nullable();
            $table->string('employment_type', 30)->default('permanent');
            $table->string('employment_status', 30)->default('active');
            $table->date('hire_date')->nullable();
            $table->decimal('base_salary', 12, 2)->default(0);
            $table->decimal('monthly_allowance', 12, 2)->default(0);
            $table->boolean('pays_sha')->default(true);
            $table->boolean('pays_nssf')->default(true);
            $table->boolean('pays_housing_levy')->default(true);
            $table->boolean('pays_paye')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'staff_number'], 'drv_staff_org_number_uq');
            $table->index(['organization_id', 'branch_id', 'is_active'], 'drv_staff_scope_active_idx');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
        });

        Schema::create('driving_payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->date('period');
            $table->string('status', 30)->default('draft');
            $table->decimal('gross_total', 14, 2)->default(0);
            $table->decimal('deductions_total', 14, 2)->default(0);
            $table->decimal('net_total', 14, 2)->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'period'], 'drv_payroll_org_period_uq');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
        });

        Schema::create('driving_payroll_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payroll_run_id');
            $table->unsignedBigInteger('staff_id');
            $table->decimal('base_salary', 12, 2);
            $table->decimal('monthly_allowance', 12, 2)->default(0);
            $table->decimal('gross_pay', 12, 2);
            $table->decimal('nssf', 12, 2)->default(0);
            $table->decimal('shif', 12, 2)->default(0);
            $table->decimal('housing_levy', 12, 2)->default(0);
            $table->decimal('paye', 12, 2)->default(0);
            $table->decimal('other_deductions', 12, 2)->default(0);
            $table->decimal('deductions', 12, 2)->default(0);
            $table->decimal('net_pay', 12, 2);
            $table->decimal('taxable_income', 12, 2)->default(0);
            $table->json('payroll_meta')->nullable();
            $table->timestamps();

            $table->unique(['payroll_run_id', 'staff_id'], 'drv_payroll_line_run_staff_uq');
            $table->foreign('payroll_run_id')->references('id')->on('driving_payroll_runs')->cascadeOnDelete();
            $table->foreign('staff_id')->references('id')->on('driving_staff')->restrictOnDelete();
        });

        Schema::create('driving_staff_salary_payments', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id')->nullable();
            $table->unsignedBigInteger('staff_id');
            $table->unsignedBigInteger('payroll_line_id')->nullable();
            $table->date('period');
            $table->decimal('amount', 12, 2);
            $table->string('method', 20)->default('cash');
            $table->string('reference', 80)->nullable();
            $table->dateTime('paid_at');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'period'], 'drv_staff_pay_org_period_idx');
            $table->index(['organization_id', 'staff_id'], 'drv_staff_pay_staff_idx');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
            $table->foreign('staff_id')->references('id')->on('driving_staff')->restrictOnDelete();
            $table->foreign('payroll_line_id')->references('id')->on('driving_payroll_lines')->nullOnDelete();
        });

        Schema::table('employees', function (Blueprint $table) {
            if (! Schema::hasColumn('employees', 'is_driving_school_staff')) {
                $table->boolean('is_driving_school_staff')->default(false);
            }
        });

        $legacyStaff = DB::table('employees')
            ->where(function ($query) {
                $query->where('employee_code', 'like', 'DRV-%')
                    ->orWhereExists(function ($payments) {
                        $payments->selectRaw('1')
                            ->from('driving_salary_payments')
                            ->whereColumn('driving_salary_payments.employee_id', 'employees.id');
                    });
            })
            ->orderBy('id')
            ->get();

        foreach ($legacyStaff as $employee) {
            DB::table('driving_staff')->insert([
                'id' => $employee->id,
                'organization_id' => $employee->organization_id,
                'branch_id' => $employee->branch_id,
                'staff_number' => str_starts_with((string) $employee->employee_code, 'DRV-')
                    ? $employee->employee_code
                    : 'DRV-LG-'.str_pad((string) $employee->id, 6, '0', STR_PAD_LEFT),
                'full_name' => $employee->full_name,
                'phone' => $employee->phone,
                'email' => $employee->email,
                'job_title' => $employee->job_title,
                'employment_type' => $employee->employment_type ?? 'permanent',
                'employment_status' => $employee->employment_status ?? 'active',
                'hire_date' => $employee->hire_date,
                'base_salary' => $employee->base_salary ?? 0,
                'monthly_allowance' => $employee->monthly_allowance ?? 0,
                'pays_sha' => $employee->pays_sha ?? true,
                'pays_nssf' => $employee->pays_nssf ?? true,
                'pays_housing_levy' => $employee->pays_housing_levy ?? true,
                'pays_paye' => $employee->pays_paye ?? true,
                'is_active' => $employee->is_active ?? true,
                'created_at' => $employee->created_at ?? now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('employees')
            ->where(function ($query) {
                $query->where('employee_code', 'like', 'DRV-%')
                    ->orWhereExists(function ($payments) {
                        $payments->selectRaw('1')
                            ->from('driving_salary_payments')
                            ->whereColumn('driving_salary_payments.employee_id', 'employees.id');
                    });
            })
            ->update(['is_driving_school_staff' => true]);

        if (Schema::hasTable('driving_salary_payments')) {
            $legacyPayments = DB::table('driving_salary_payments')
                ->join('driving_staff', 'driving_staff.id', '=', 'driving_salary_payments.employee_id')
                ->select([
                    'driving_salary_payments.organization_id',
                    'driving_salary_payments.branch_id',
                    'driving_staff.id as staff_id',
                    'driving_salary_payments.period',
                    'driving_salary_payments.amount',
                    'driving_salary_payments.method',
                    'driving_salary_payments.reference',
                    'driving_salary_payments.paid_at',
                    'driving_salary_payments.notes',
                    'driving_salary_payments.created_by',
                    'driving_salary_payments.created_at',
                    'driving_salary_payments.updated_at',
                ])
                ->get();

            foreach ($legacyPayments as $payment) {
                DB::table('driving_staff_salary_payments')->insert([
                    ...((array) $payment),
                ]);
            }
        }

    }

    public function down(): void
    {
        Schema::dropIfExists('driving_staff_salary_payments');
        Schema::dropIfExists('driving_payroll_lines');
        Schema::dropIfExists('driving_payroll_runs');
        Schema::dropIfExists('driving_staff');

        if (Schema::hasColumn('employees', 'is_driving_school_staff')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->dropColumn('is_driving_school_staff');
            });
        }
    }
};
