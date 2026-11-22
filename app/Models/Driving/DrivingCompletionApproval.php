<?php

namespace App\Models\Driving;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingCompletionApproval extends Model
{
    protected $fillable = [
        'organization_id', 'enrolment_id', 'status', 'checklist', 'notes', 'approved_by', 'approved_on',
    ];

    protected $casts = [
        'checklist' => 'array',
        'approved_on' => 'datetime',
    ];

    public function enrolment(): BelongsTo
    {
        return $this->belongsTo(DrivingEnrolment::class, 'enrolment_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'approved_by');
    }
}
