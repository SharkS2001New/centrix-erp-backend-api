<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductAttributeDefinition extends Model
{
    protected $fillable = [
        'organization_id',
        'branch_id',
        'attribute_key',
        'label',
        'value_type',
        'enabled',
        'is_required',
        'sort_order',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'is_required' => 'boolean',
        'sort_order' => 'integer',
    ];
}
