<?php

namespace App\Models\Driving;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingCurriculumTopic extends Model
{
    protected $fillable = [
        'organization_id',
        'unit_id',
        'name',
        'description',
        'objectives',
        'duration_minutes',
        'theory_minutes',
        'practical_minutes',
        'training_method',
        'instructor_notes',
        'assessment_requirement',
        'sort_order',
    ];

    protected $casts = [
        'duration_minutes' => 'integer',
        'theory_minutes' => 'integer',
        'practical_minutes' => 'integer',
        'sort_order' => 'integer',
    ];

    public function unit(): BelongsTo
    {
        return $this->belongsTo(DrivingCurriculumUnit::class, 'unit_id');
    }
}
