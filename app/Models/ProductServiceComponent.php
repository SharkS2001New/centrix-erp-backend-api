<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductServiceComponent extends Model
{
    protected $table = 'product_service_components';

    protected $fillable = [
        'organization_id',
        'service_product_code',
        'component_product_code',
        'quantity',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
    ];

    public function serviceProduct()
    {
        return $this->belongsTo(Product::class, 'service_product_code', 'product_code');
    }

    public function component()
    {
        return $this->belongsTo(Product::class, 'component_product_code', 'product_code')
            ->where('products.organization_id', $this->organization_id);
    }
}
