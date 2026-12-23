<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceLaborerLoanRepayment extends Model
{
    protected $table = 'service_laborer_loan_repayments';

    protected $fillable = [
        'organization_id',
        'branch_id',
        'service_laborer_id',
        'loan_id',
        'payout_id',
        'repaid_on',
        'amount',
        'payment_method_id',
        'payment_method_name',
        'note',
        'recorded_by',
    ];

    protected $casts = [
        'repaid_on' => 'date',
        'amount' => 'decimal:2',
    ];
}
