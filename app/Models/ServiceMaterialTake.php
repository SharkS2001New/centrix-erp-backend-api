<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceMaterialTake extends Model
{
    protected $table = 'service_material_takes';

    protected $fillable = [
        'organization_id',
        'branch_id',
        'sale_id',
        'sale_item_id',
        'line_no',
        'service_name',
        'customer_name',
        'item_name',
        'quantity',
        'amount',
        'paid_amount',
        'is_paid',
        'supplier_id',
        'taken_by_casuals',
        'taken_by_name',
        'taken_on',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'is_paid' => 'boolean',
        'taken_by_casuals' => 'boolean',
        'taken_on' => 'date',
    ];

    public function supplier()
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }
}
