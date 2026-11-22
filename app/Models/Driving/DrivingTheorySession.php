<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DrivingTheorySession extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'course_id', 'module_id', 'unit_id', 'topic_id',
        'instructor_id', 'classroom', 'group_name', 'starts_at', 'ends_at', 'capacity',
        'notes', 'status', 'created_by',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'capacity' => 'integer',
    ];

    public function course(): BelongsTo
    {
        return $this->belongsTo(DrivingCourse::class, 'course_id');
    }

    public function module(): BelongsTo
    {
        return $this->belongsTo(DrivingCurriculumModule::class, 'module_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(DrivingCurriculumUnit::class, 'unit_id');
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(DrivingCurriculumTopic::class, 'topic_id');
    }

    public function instructor(): BelongsTo
    {
        return $this->belongsTo(DrivingInstructor::class, 'instructor_id');
    }

    public function students(): BelongsToMany
    {
        return $this->belongsToMany(DrivingStudent::class, 'driving_theory_session_students', 'session_id', 'student_id')
            ->withPivot(['id', 'enrolment_id']);
    }

    public function attendance(): HasMany
    {
        return $this->hasMany(DrivingTheoryAttendance::class, 'session_id');
    }
}
