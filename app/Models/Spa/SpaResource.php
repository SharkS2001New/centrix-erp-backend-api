<?php

namespace App\Models\Spa;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Branch;

class SpaResource extends Model
{
    protected $table = 'spa_resources';

    protected $fillable = [
        'organization_id', 'branch_id', 'name', 'type', 'description', 'status',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }
}
