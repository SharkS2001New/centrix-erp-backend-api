<?php

namespace App\Models;

use App\Models\Relations\BelongsToProductByParent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierReturnDocumentLine extends Model
{
    protected $fillable = [
        'document_id',
        'product_code',
        'product_name',
        'quantity',
        'package_type',
        'package_type_label',
        'uom_label',
        'stock_location',
        'reason',
        'lpo_txn_id',
        'stock_deduct_qty',
        'serialized_unit_ids',
    ];

    protected $casts = [
        'quantity' => 'float',
        'stock_deduct_qty' => 'float',
        'serialized_unit_ids' => 'array',
    ];

    public function document(): BelongsTo
    {
        return $this->belongsTo(SupplierReturnDocument::class, 'document_id');
    }

    public function product(): BelongsToProductByParent
    {
        $product = $this->newRelatedInstance(Product::class);

        return new BelongsToProductByParent(
            $product->newQuery(),
            $this,
            'product_code',
            'product_code',
            'product',
            'supplier_return_documents',
            'document_id',
        );
    }
}
