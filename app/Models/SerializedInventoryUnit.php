<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SerializedInventoryUnit extends Model
{
    protected $table = 'serialized_inventory_units';

    protected $appends = ['imei', 'imei_2'];

    protected $fillable = [
        'organization_id',
        'product_code',
        'branch_id',
        'stock_location',
        'status',
        'assigned_user_id',
        'sale_id',
        'sale_item_id',
        'created_by',
    ];

    public function identifiers(): HasMany
    {
        return $this->hasMany(SerializedInventoryIdentifier::class, 'unit_id')
            ->orderBy('slot');
    }

    protected function getImeiAttribute(): ?string
    {
        return $this->identifiers->firstWhere('slot', 1)?->imei;
    }

    protected function getImei2Attribute(): ?string
    {
        return $this->identifiers->firstWhere('slot', 2)?->imei;
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(SerializedInventoryMovement::class, 'unit_id');
    }
}
