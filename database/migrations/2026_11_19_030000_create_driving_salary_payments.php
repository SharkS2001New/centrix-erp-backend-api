<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driving_salary_payments', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id')->nullable();
            $table->integer('employee_id');
            $table->foreign('employee_id')->references('id')->on('employees')->cascadeOnDelete();
            $table->date('period');
            $table->decimal('amount', 12, 2);
            $table->string('method', 20)->default('cash');
            $table->string('reference', 80)->nullable();
            $table->dateTime('paid_at');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'period'], 'drv_salary_org_period_idx');
            $table->index(['organization_id', 'employee_id'], 'drv_salary_employee_idx');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->integer('manager_employee_id')->nullable()->after('branch_email');
            $table->foreign('manager_employee_id')->references('id')->on('employees')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('manager_employee_id');
        });

        Schema::dropIfExists('driving_salary_payments');
    }
};
