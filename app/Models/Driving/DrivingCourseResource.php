<?php

namespace App\Models\Driving;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingCourseResource extends Model
{
    protected $fillable = [
        'organization_id', 'course_id', 'module_id', 'unit_id', 'topic_id', 'kind', 'title',
        'summary', 'body', 'url', 'file_path', 'mime_type', 'file_size',
        'duration_minutes', 'sort_order', 'is_active',
    ];

    protected $casts = [
        'duration_minutes' => 'integer',
        'file_size' => 'integer',
        'sort_order' => 'integer',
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

    public function unit(): BelongsTo
    {
        return $this->belongsTo(DrivingCurriculumUnit::class, 'unit_id');
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(DrivingCurriculumTopic::class, 'topic_id');
    }
}
