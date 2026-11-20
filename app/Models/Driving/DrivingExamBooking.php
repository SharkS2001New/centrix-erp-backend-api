<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingExamBooking extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'student_id', 'enrolment_id', 'kind', 'scheduled_on',
        'scheduled_time', 'location', 'status', 'score', 'notes', 'created_by',
    ];

    protected $casts = [
        'scheduled_on' => 'date',
        'score' => 'decimal:2',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(DrivingStudent::class, 'student_id');
    }

    public function enrolment(): BelongsTo
    {
        return $this->belongsTo(DrivingEnrolment::class, 'enrolment_id');
    }
}
