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
        'customer_name',
        'recorded_by',
        'sale_id',
        'sale_item_id',
        'reversed_at',
    ];

    protected $casts = [
        'work_date' => 'date',
        'amount' => 'decimal:2',
        'reversed_at' => 'datetime',
    ];
}
