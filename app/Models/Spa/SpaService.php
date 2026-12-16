<?php

namespace App\Models\Spa;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Branch;

class SpaService extends Model
{
    protected $table = 'spa_services';

    protected $fillable = [
        'organization_id', 'branch_id', 'name', 'category', 'description',
        'price', 'duration_minutes', 'processing_minutes', 'active', 'commission_percent', 'combo',
        'staff_ids', 'image_url',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'duration_minutes' => 'integer',
        'active' => 'boolean',
        'commission_percent' => 'decimal:2',
        'combo' => 'boolean',
        'staff_ids' => 'array',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }
}
