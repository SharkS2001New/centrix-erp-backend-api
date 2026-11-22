<?php

namespace App\Models\Driving;

use App\Models\Branch;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DrivingStaff extends Model
{
    protected $table = 'driving_staff';

    protected $appends = ['employee_code'];

    protected $fillable = [
        'organization_id',
        'branch_id',
        'staff_number',
        'full_name',
        'phone',
        'email',
        'job_title',
        'employment_type',
        'employment_status',
        'hire_date',
        'base_salary',
        'monthly_allowance',
        'pays_sha',
        'pays_nssf',
        'pays_housing_levy',
        'pays_paye',
        'is_active',
    ];

    protected $casts = [
        'hire_date' => 'date',
        'base_salary' => 'decimal:2',
        'monthly_allowance' => 'decimal:2',
        'pays_sha' => 'boolean',
        'pays_nssf' => 'boolean',
        'pays_housing_levy' => 'boolean',
        'pays_paye' => 'boolean',
        'is_active' => 'boolean',
    ];

    protected function employeeCode(): Attribute
    {
        return Attribute::get(fn () => $this->staff_number);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function payrollLines(): HasMany
    {
        return $this->hasMany(DrivingPayrollLine::class, 'staff_id');
    }

    public function salaryPayments(): HasMany
    {
        return $this->hasMany(DrivingSalaryPayment::class, 'staff_id');
    }

    public function attendance(): HasMany
    {
        return $this->hasMany(DrivingStaffAttendance::class, 'staff_id');
    }

    public function payItems(): HasMany
    {
        return $this->hasMany(DrivingStaffPayItem::class, 'staff_id');
    }
}
