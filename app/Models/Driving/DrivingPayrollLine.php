<?php

namespace App\Models\Driving;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingPayrollLine extends Model
{
    protected $table = 'driving_payroll_lines';

    protected $fillable = [
        'payroll_run_id',
        'staff_id',
        'base_salary',
        'monthly_allowance',
        'overtime_pay',
        'commissions',
        'gross_pay',
        'nssf',
        'shif',
        'housing_levy',
        'paye',
        'cash_advance',
        'other_deductions',
        'deductions',
        'net_pay',
        'taxable_income',
        'payroll_meta',
    ];

    protected $casts = [
        'base_salary' => 'decimal:2',
        'monthly_allowance' => 'decimal:2',
        'overtime_pay' => 'decimal:2',
        'commissions' => 'decimal:2',
        'gross_pay' => 'decimal:2',
        'nssf' => 'decimal:2',
        'shif' => 'decimal:2',
        'housing_levy' => 'decimal:2',
        'paye' => 'decimal:2',
        'cash_advance' => 'decimal:2',
        'other_deductions' => 'decimal:2',
        'deductions' => 'decimal:2',
        'net_pay' => 'decimal:2',
        'taxable_income' => 'decimal:2',
        'payroll_meta' => 'array',
    ];

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(DrivingPayrollRun::class, 'payroll_run_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(DrivingStaff::class, 'staff_id');
    }
}
