<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceLaborer extends Model
{
    protected $table = 'service_laborers';

    protected $fillable = [
        'organization_id',
        'full_name',
        'phone',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
