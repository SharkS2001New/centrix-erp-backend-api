<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceLaborerLevel extends Model
{
    protected $table = 'service_laborer_levels';

    protected $fillable = [
        'organization_id',
        'name',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];
}
