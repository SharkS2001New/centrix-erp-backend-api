<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DrivingInstructor extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'user_id', 'instructor_number', 'full_name', 'phone',
        'email', 'licence_info', 'licence_expires_on', 'working_hours', 'lesson_pay', 'status',
    ];

    protected $casts = [
        'working_hours' => 'array',
        'lesson_pay' => 'decimal:2',
        'licence_expires_on' => 'date',
    ];

    public function lessons(): HasMany
    {
        return $this->hasMany(DrivingLesson::class, 'instructor_id');
    }
}
