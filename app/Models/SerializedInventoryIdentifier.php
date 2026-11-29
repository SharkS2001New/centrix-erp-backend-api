<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SerializedInventoryIdentifier extends Model
{
    public $timestamps = false;

    protected $table = 'serialized_inventory_identifiers';

    protected $hidden = ['normalized_imei'];

    protected $fillable = [
        'organization_id',
        'unit_id',
        'slot',
        'imei',
        'normalized_imei',
    ];

    public function unit(): BelongsTo
    {
        return $this->belongsTo(SerializedInventoryUnit::class, 'unit_id');
    }
}
