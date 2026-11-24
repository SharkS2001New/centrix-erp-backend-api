<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingRefund extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'payment_id', 'amount', 'reason', 'authorized_by', 'refunded_on',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'refunded_on' => 'date',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(DrivingPayment::class, 'payment_id');
    }
}
