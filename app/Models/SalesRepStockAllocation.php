<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesRepStockAllocation extends Model
{
    protected $table = 'sales_rep_stock_allocations';

    protected $fillable = [
        'organization_id',
        'branch_id',
        'product_code',
        'stock_location',
        'user_id',
        'remaining_quantity',
    ];

    protected $casts = [
        'remaining_quantity' => 'decimal:3',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_code', 'product_code');
    }
}
