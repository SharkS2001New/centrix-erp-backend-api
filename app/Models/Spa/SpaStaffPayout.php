<?php

namespace App\Models\Spa;

use Illuminate\Database\Eloquent\Model;

class SpaStaffPayout extends Model
{
    public $timestamps = false;

    protected $table = 'spa_staff_payouts';

    protected $fillable = [
        'organization_id', 'branch_id', 'staff_id', 'period', 'kind',
        'amount', 'note', 'paid_by', 'paid_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];
}
