<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockReceiptLotBalance extends Model
{
    protected $fillable = [
        'stock_receipt_id',
        'organization_id',
        'product_code',
        'branch_id',
        'stock_location',
        'quantity_on_hand',
        'cleared_at',
        'cleared_by',
        'cleared_qty',
        'clear_reason',
        'pending_action_request_id',
    ];

    protected $casts = [
        'quantity_on_hand' => 'float',
        'cleared_at' => 'datetime',
        'cleared_qty' => 'float',
    ];

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(StockReceipt::class, 'stock_receipt_id');
    }
}
