<?php

namespace App\Models\Driving;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DrivingCurriculumTemplate extends Model
{
    protected $fillable = ['organization_id', 'course_id', 'name', 'description', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function course(): BelongsTo
    {
        return $this->belongsTo(DrivingCourse::class, 'course_id');
    }

    public function modules(): HasMany
    {
        return $this->hasMany(DrivingCurriculumModule::class, 'template_id')->orderBy('sort_order')->orderBy('id');
    }
}
