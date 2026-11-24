<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DrivingTheoryAssessment extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'course_id', 'name', 'type', 'total_marks',
        'pass_mark', 'duration_minutes', 'question_count', 'randomize_questions',
        'shuffle_answers', 'attempt_limit', 'auto_mark', 'retake_rules',
        'available_from', 'available_to', 'instructions', 'is_active',
    ];

    protected $casts = [
        'total_marks' => 'decimal:2',
        'pass_mark' => 'decimal:2',
        'duration_minutes' => 'integer',
        'question_count' => 'integer',
        'randomize_questions' => 'boolean',
        'shuffle_answers' => 'boolean',
        'attempt_limit' => 'integer',
        'auto_mark' => 'boolean',
        'available_from' => 'datetime',
        'available_to' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function course(): BelongsTo
    {
        return $this->belongsTo(DrivingCourse::class, 'course_id');
    }

    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(DrivingQuestion::class, 'driving_theory_assessment_questions', 'assessment_id', 'question_id')
            ->withPivot(['sort_order', 'marks'])
            ->orderBy('driving_theory_assessment_questions.sort_order')
            ->orderBy('driving_theory_assessment_questions.id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(DrivingTheoryAttempt::class, 'assessment_id');
    }
}
