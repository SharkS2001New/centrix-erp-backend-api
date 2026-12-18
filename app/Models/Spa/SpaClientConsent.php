<?php

namespace App\Models\Spa;

use Illuminate\Database\Eloquent\Model;

class SpaClientConsent extends Model
{
    protected $table = 'spa_client_consents';

    public $timestamps = false;

    protected $fillable = [
        'organization_id',
        'customer_num',
        'consent_type',
        'consented',
        'disclosure',
        'capture_method',
        'recorded_by',
        'recorded_at',
    ];

    protected $casts = [
        'consented' => 'boolean',
        'recorded_at' => 'datetime',
    ];
}
