<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganizationProduct;
use Illuminate\Database\Eloquent\Model;

class SalesRepStockAllocation extends Model
{
    use BelongsToOrganizationProduct;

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

}
