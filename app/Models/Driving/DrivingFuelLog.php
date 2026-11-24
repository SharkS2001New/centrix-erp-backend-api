<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingFuelLog extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'vehicle_id', 'filled_on', 'litres',
        'cost', 'odometer', 'station', 'notes', 'recorded_by',
    ];

    protected $casts = [
        'filled_on' => 'date',
        'litres' => 'decimal:2',
        'cost' => 'decimal:2',
        'odometer' => 'integer',
    ];

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(DrivingVehicle::class, 'vehicle_id');
    }
}
