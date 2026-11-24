<?php

namespace App\Models\Driving;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingQuestion extends Model
{
    protected $table = 'driving_question_bank';

    protected $fillable = [
        'organization_id', 'course_id', 'module_id', 'topic_id', 'question', 'type',
        'options', 'correct_answer', 'explanation', 'difficulty', 'marks', 'image_url',
        'category', 'tags', 'licence_category', 'is_active',
    ];

    protected $casts = [
        'options' => 'array',
        'correct_answer' => 'array',
        'tags' => 'array',
        'marks' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function course(): BelongsTo
    {
        return $this->belongsTo(DrivingCourse::class, 'course_id');
    }

    public function module(): BelongsTo
    {
        return $this->belongsTo(DrivingCurriculumModule::class, 'module_id');
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(DrivingCurriculumTopic::class, 'topic_id');
    }
}
