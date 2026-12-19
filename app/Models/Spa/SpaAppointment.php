<?php

namespace App\Models\Spa;

use App\Models\Branch;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SpaAppointment extends Model
{
    protected $table = 'spa_appointments';

    protected $fillable = [
        'organization_id', 'branch_id', 'customer_num', 'service_id', 'resource_id', 'staff_id',
        'customer_name', 'customer_phone', 'starts_at', 'ends_at', 'status', 'notes',
        'reminder_sent_at', 'deposit_required_amount',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'reminder_sent_at' => 'datetime',
        'deposit_required_amount' => 'decimal:2',
    ];

    public function service(): BelongsTo
    {
        return $this->belongsTo(SpaService::class, 'service_id');
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(SpaResource::class, 'resource_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'staff_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }
}
