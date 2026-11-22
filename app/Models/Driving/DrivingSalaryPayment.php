<?php

namespace App\Models\Driving;

use App\Models\Branch;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingSalaryPayment extends Model
{
    protected $table = 'driving_staff_salary_payments';

    protected $fillable = [
        'organization_id',
        'branch_id',
        'staff_id',
        'payroll_line_id',
        'period',
        'amount',
        'method',
        'reference',
        'paid_at',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'period' => 'date',
        'paid_at' => 'datetime',
        'amount' => 'decimal:2',
    ];

    public function staff(): BelongsTo
    {
        return $this->belongsTo(DrivingStaff::class, 'staff_id');
    }

    public function payrollLine(): BelongsTo
    {
        return $this->belongsTo(DrivingPayrollLine::class, 'payroll_line_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }
}
