<?php

namespace App\Models\Spa;

use Illuminate\Database\Eloquent\Model;

class SpaStaffSchedule extends Model
{
    protected $table = 'spa_staff_schedules';

    protected $fillable = [
        'organization_id',
        'branch_id',
        'staff_id',
        'day_of_week',
        'is_working',
        'start_time',
        'end_time',
        'break_start',
        'break_end',
    ];

    protected $casts = [
        'day_of_week' => 'integer',
        'is_working' => 'boolean',
    ];
}
