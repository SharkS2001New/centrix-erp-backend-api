<?php

namespace App\Models\Driving;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DrivingTheoryAttempt extends Model
{
    protected $fillable = [
        'organization_id', 'assessment_id', 'student_id', 'enrolment_id', 'attempt_number',
        'started_at', 'submitted_at', 'score', 'max_score', 'percentage', 'passed',
        'duration_seconds', 'recorded_by',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'submitted_at' => 'datetime',
        'score' => 'decimal:2',
        'max_score' => 'decimal:2',
        'percentage' => 'decimal:2',
        'passed' => 'boolean',
        'attempt_number' => 'integer',
        'duration_seconds' => 'integer',
    ];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(DrivingTheoryAssessment::class, 'assessment_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(DrivingStudent::class, 'student_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(DrivingTheoryAttemptAnswer::class, 'attempt_id');
    }
}
