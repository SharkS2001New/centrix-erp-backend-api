<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class ServiceLaborer extends Model
{
    protected $table = 'service_laborers';

    protected $fillable = [
        'organization_id',
        'full_name',
        'phone',
        'id_number',
        'level_id',
        'is_active',
        'is_org_wide',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_org_wide' => 'boolean',
    ];

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(
            Branch::class,
            'service_laborer_branches',
            'service_laborer_id',
            'branch_id',
        )->withPivot('organization_id');
    }
}
