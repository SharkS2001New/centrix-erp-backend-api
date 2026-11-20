<?php

namespace App\Models\Driving\Concerns;

use App\Models\Branch;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait HasBranch
{
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }
}
