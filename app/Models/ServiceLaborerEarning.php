<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceLaborerEarning extends Model
{
    protected $table = 'service_laborer_earnings';

    protected $fillable = [
        'organization_id',
        'branch_id',
        'service_laborer_id',
        'work_date',
        'amount',
        'description',
        'recorded_by',
    ];

    protected $casts = [
        'work_date' => 'date',
        'amount' => 'decimal:2',
    ];
}
