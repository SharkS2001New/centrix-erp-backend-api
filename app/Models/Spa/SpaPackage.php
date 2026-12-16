<?php

namespace App\Models\Spa;

use Illuminate\Database\Eloquent\Model;

class SpaPackage extends Model
{
    protected $table = 'spa_packages';

    protected $fillable = [
        'organization_id', 'branch_id', 'customer_num', 'name',
        'total_sessions', 'remaining_sessions', 'price',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'total_sessions' => 'integer',
        'remaining_sessions' => 'integer',
    ];
}
