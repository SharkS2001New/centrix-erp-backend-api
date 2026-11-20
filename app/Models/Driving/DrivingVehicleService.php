<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use Illuminate\Database\Eloquent\Model;

class DrivingVehicleService extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'vehicle_id', 'serviced_on', 'odometer', 'cost', 'notes',
    ];

    protected $casts = [
        'serviced_on' => 'date:Y-m-d',
        'odometer' => 'integer',
        'cost' => 'decimal:2',
    ];
}
