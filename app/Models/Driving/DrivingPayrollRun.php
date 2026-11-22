<?php

namespace App\Models\Driving;

use App\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DrivingPayrollRun extends Model
{
    protected $table = 'driving_payroll_runs';

    protected $fillable = [
        'organization_id',
        'period',
        'status',
        'gross_total',
        'deductions_total',
        'net_total',
        'created_by',
        'approved_by',
        'approved_at',
        'paid_at',
    ];

    protected $casts = [
        'period' => 'date',
        'gross_total' => 'decimal:2',
        'deductions_total' => 'decimal:2',
        'net_total' => 'decimal:2',
        'approved_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DrivingPayrollLine::class, 'payroll_run_id');
    }
}
