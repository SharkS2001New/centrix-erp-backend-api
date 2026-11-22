<?php

namespace App\Models\Driving;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DrivingCurriculumUnit extends Model
{
    protected $fillable = ['organization_id', 'module_id', 'name', 'description', 'sort_order'];

    protected $casts = ['sort_order' => 'integer'];

    public function module(): BelongsTo
    {
        return $this->belongsTo(DrivingCurriculumModule::class, 'module_id');
    }

    public function topics(): HasMany
    {
        return $this->hasMany(DrivingCurriculumTopic::class, 'unit_id')->orderBy('sort_order')->orderBy('id');
    }
}
