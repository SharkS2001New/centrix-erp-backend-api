<?php

namespace App\Models\Driving;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingCourseResource extends Model
{
    protected $fillable = [
        'organization_id', 'course_id', 'kind', 'title', 'summary', 'body', 'url',
        'duration_minutes', 'sort_order', 'is_active',
    ];

    protected $casts = [
        'duration_minutes' => 'integer',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    public function course(): BelongsTo
    {
        return $this->belongsTo(DrivingCourse::class, 'course_id');
    }
}
