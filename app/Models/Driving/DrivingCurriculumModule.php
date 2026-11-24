<?php

namespace App\Models\Driving;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DrivingCurriculumModule extends Model
{
    protected $fillable = ['organization_id', 'template_id', 'name', 'description', 'sort_order'];

    protected $casts = ['sort_order' => 'integer'];

    public function template(): BelongsTo
    {
        return $this->belongsTo(DrivingCurriculumTemplate::class, 'template_id');
    }

    public function units(): HasMany
    {
        return $this->hasMany(DrivingCurriculumUnit::class, 'module_id')->orderBy('sort_order')->orderBy('id');
    }
}
