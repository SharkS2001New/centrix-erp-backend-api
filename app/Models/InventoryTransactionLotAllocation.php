<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryTransactionLotAllocation extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'inventory_transaction_id',
        'stock_receipt_id',
        'organization_id',
        'product_code',
        'branch_id',
        'stock_location',
        'quantity_change',
        'source_transaction_id',
        'source_sale_id',
        'created_at',
    ];

    protected $casts = [
        'quantity_change' => 'float',
    ];
}
