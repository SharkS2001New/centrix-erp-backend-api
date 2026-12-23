<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceLaborerLoan extends Model
{
    protected $table = 'service_laborer_loans';

    protected $fillable = [
        'organization_id',
        'branch_id',
        'service_laborer_id',
        'issued_on',
        'amount',
        'balance',
        'installment_amount',
        'interest_enabled',
        'interest_rate',
        'interest_period',
        'interest_amount',
        'expected_total',
        'estimated_payments',
        'payment_method_id',
        'payment_method_name',
        'note',
        'status',
        'recorded_by',
        'expense_id',
        'action_request_id',
    ];

    protected $casts = [
        'issued_on' => 'date',
        'amount' => 'decimal:2',
        'balance' => 'decimal:2',
        'installment_amount' => 'decimal:2',
        'interest_enabled' => 'boolean',
        'interest_rate' => 'decimal:4',
        'interest_amount' => 'decimal:2',
        'expected_total' => 'decimal:2',
        'estimated_payments' => 'integer',
    ];
}
