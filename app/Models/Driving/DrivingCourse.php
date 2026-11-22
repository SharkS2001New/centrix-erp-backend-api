<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DrivingCourse extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'code', 'name', 'licence_category', 'category', 'subcategory',
        'description', 'image_url', 'theory_lessons', 'practical_lessons', 'lesson_minutes',
        'duration_weeks', 'theory_hours', 'practical_hours', 'attendance_requirement_percent',
        'assessment_requirements', 'prerequisites', 'certificate_enabled', 'certificate_title',
        'currency', 'price', 'registration_fee', 'instalment_count', 'is_active', 'archived_at',
    ];

    protected $casts = [
        'theory_lessons' => 'integer',
        'practical_lessons' => 'integer',
        'lesson_minutes' => 'integer',
        'duration_weeks' => 'integer',
        'theory_hours' => 'decimal:1',
        'practical_hours' => 'decimal:1',
        'attendance_requirement_percent' => 'integer',
        'assessment_requirements' => 'array',
        'certificate_enabled' => 'boolean',
        'price' => 'decimal:2',
        'registration_fee' => 'decimal:2',
        'instalment_count' => 'integer',
        'is_active' => 'boolean',
        'archived_at' => 'datetime',
    ];

    public function enrolments(): HasMany
    {
        return $this->hasMany(DrivingEnrolment::class, 'course_id');
    }

    public function packages(): HasMany
    {
        return $this->hasMany(DrivingCoursePackage::class, 'course_id');
    }

    public function instructors(): BelongsToMany
    {
        return $this->belongsToMany(DrivingInstructor::class, 'driving_course_instructors', 'course_id', 'instructor_id')
            ->withPivot('organization_id')
            ->withTimestamps();
    }

    public function curriculumTemplates(): HasMany
    {
        return $this->hasMany(DrivingCurriculumTemplate::class, 'course_id');
    }
}
