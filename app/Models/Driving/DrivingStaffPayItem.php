<?php

namespace App\Models\Driving;

use App\Models\Branch;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingStaffPayItem extends Model
{
    protected $table = 'driving_staff_pay_items';

    public const TYPES = ['overtime', 'commission', 'bonus', 'advance', 'deduction'];

    protected $fillable = [
        'organization_id',
        'branch_id',
        'staff_id',
        'period',
        'type',
        'amount',
        'hours',
        'description',
        'payroll_line_id',
        'created_by',
    ];

    protected $casts = [
        'period' => 'date',
        'amount' => 'decimal:2',
        'hours' => 'decimal:2',
    ];

    public function isEarning(): bool
    {
        return in_array($this->type, ['overtime', 'commission', 'bonus'], true);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(DrivingStaff::class, 'staff_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function payrollLine(): BelongsTo
    {
        return $this->belongsTo(DrivingPayrollLine::class, 'payroll_line_id');
    }
}
