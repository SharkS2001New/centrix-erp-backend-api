<?php

namespace App\Models\Driving;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingTheoryAttemptAnswer extends Model
{
    protected $fillable = ['attempt_id', 'question_id', 'answer', 'is_correct', 'marks_awarded'];

    protected $casts = [
        'answer' => 'array',
        'is_correct' => 'boolean',
        'marks_awarded' => 'decimal:2',
    ];

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(DrivingTheoryAttempt::class, 'attempt_id');
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(DrivingQuestion::class, 'question_id');
    }
}
