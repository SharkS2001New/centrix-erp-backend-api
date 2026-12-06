<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SerializedInventoryMovement extends Model
{
    public $timestamps = false;

    protected $table = 'serialized_inventory_movements';

    protected $fillable = [
        'organization_id',
        'unit_id',
        'movement_type',
        'from_branch_id',
        'to_branch_id',
        'from_location',
        'to_location',
        'from_user_id',
        'to_user_id',
        'sale_id',
        'reference_type',
        'reference_id',
        'created_by',
        'return_reason',
        'return_note',
        'created_at',
    ];

    public function unit(): BelongsTo
    {
        return $this->belongsTo(SerializedInventoryUnit::class, 'unit_id');
    }
}
