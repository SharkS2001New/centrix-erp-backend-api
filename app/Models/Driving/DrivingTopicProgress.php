<?php

namespace App\Models\Driving;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingTopicProgress extends Model
{
    protected $table = 'driving_topic_progress';

    protected $fillable = [
        'organization_id',
        'enrolment_id',
        'topic_id',
        'status',
        'completed_at',
        'completed_by',
        'notes',
    ];

    protected $casts = [
        'completed_at' => 'datetime',
    ];

    public function enrolment(): BelongsTo
    {
        return $this->belongsTo(DrivingEnrolment::class, 'enrolment_id');
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(DrivingCurriculumTopic::class, 'topic_id');
    }
}
