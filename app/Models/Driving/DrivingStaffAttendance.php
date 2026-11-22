<?php

namespace App\Models\Driving;

use App\Models\Branch;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingStaffAttendance extends Model
{
    protected $table = 'driving_staff_attendance';

    protected $fillable = [
        'organization_id',
        'branch_id',
        'staff_id',
        'work_date',
        'status',
        'check_in',
        'check_out',
        'hours_worked',
        'overtime_hours',
        'notes',
        'source',
        'device_identifier',
        'recorded_by',
    ];

    protected $casts = [
        'work_date' => 'date',
        'hours_worked' => 'decimal:2',
        'overtime_hours' => 'decimal:2',
    ];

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
}
