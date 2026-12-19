<?php

namespace App\Models\Spa;

use Illuminate\Database\Eloquent\Model;

class SpaDepositTransaction extends Model
{
    protected $table = 'spa_deposit_transactions';

    protected $fillable = [
        'organization_id',
        'branch_id',
        'appointment_id',
        'customer_num',
        'transaction_type',
        'source_transaction_id',
        'sale_id',
        'sale_payment_id',
        'account_credit_transaction_id',
        'payment_method_id',
        'amount',
        'reference_number',
        'idempotency_key',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];
}
