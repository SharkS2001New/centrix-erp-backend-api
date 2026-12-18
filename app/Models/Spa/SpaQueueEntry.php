<?php

namespace App\Models\Spa;

use App\Models\Branch;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SpaQueueEntry extends Model
{
    protected $table = 'spa_queue_entries';

    protected $fillable = [
        'organization_id', 'branch_id', 'appointment_id', 'customer_num', 'service_id', 'resource_id',
        'staff_id', 'queue_number', 'customer_name', 'customer_phone', 'arrived_at',
        'started_at', 'status', 'notes', 'queue_position',
    ];

    protected $casts = [
        'arrived_at' => 'datetime',
        'started_at' => 'datetime',
        'queue_position' => 'integer',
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

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(SpaAppointment::class, 'appointment_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }
}
