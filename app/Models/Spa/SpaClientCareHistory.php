<?php

namespace App\Models\Spa;

use Illuminate\Database\Eloquent\Model;

class SpaClientCareHistory extends Model
{
    protected $table = 'spa_client_care_history';

    public $timestamps = false;

    protected $fillable = [
        'organization_id',
        'customer_num',
        'formula',
        'allergies',
        'notes',
        'patch_tested_at',
        'recorded_by',
        'recorded_at',
    ];

    protected $casts = [
        'patch_tested_at' => 'datetime',
        'recorded_at' => 'datetime',
    ];
}
