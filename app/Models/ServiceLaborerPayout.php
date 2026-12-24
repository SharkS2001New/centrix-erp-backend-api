<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceLaborerPayout extends Model
{
    protected $table = 'service_laborer_payouts';

    protected $fillable = [
        'organization_id',
        'branch_id',
        'service_laborer_id',
        'week_start',
        'period_start',
        'period_end',
        'paid_on',
        'amount',
        'loan_deduction',
        'expense_group_id',
        'payment_method_id',
        'weekly_payout_group_id',
        'payment_method_name',
        'expense_id',
        'action_request_id',
        'status',
        'recorded_by',
        'reversed_at',
        'reversed_by',
    ];

    protected $casts = [
        'week_start' => 'date',
        'paid_on' => 'date',
        'amount' => 'decimal:2',
        'loan_deduction' => 'decimal:2',
        'reversed_at' => 'datetime',
    ];
}
