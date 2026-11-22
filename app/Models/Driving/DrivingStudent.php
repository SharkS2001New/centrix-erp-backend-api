<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DrivingStudent extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'student_number', 'full_name', 'phone', 'email',
        'id_document_type', 'id_document_number', 'date_of_birth', 'address',
        'emergency_name', 'emergency_phone', 'registered_on', 'preferred_instructor_id',
        'learner_permit_number', 'learner_permit_expires_on',
        'status', 'notes',
    ];

    protected $casts = [
        'date_of_birth' => 'date',
        'registered_on' => 'date',
        'learner_permit_expires_on' => 'date',
    ];

    public function enrolments(): HasMany
    {
        return $this->hasMany(DrivingEnrolment::class, 'student_id');
    }

    public function lessons(): HasMany
    {
        return $this->hasMany(DrivingLesson::class, 'student_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(DrivingInvoice::class, 'student_id');
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(DrivingAssessment::class, 'student_id');
    }

    public function attendanceLogs(): HasMany
    {
        return $this->hasMany(DrivingAttendanceLog::class, 'student_id');
    }

    public function credits(): HasMany
    {
        return $this->hasMany(DrivingLessonCredit::class, 'student_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(DrivingStudentDocument::class, 'student_id');
    }

    public function preferredInstructor(): BelongsTo
    {
        return $this->belongsTo(DrivingInstructor::class, 'preferred_instructor_id');
    }
}
