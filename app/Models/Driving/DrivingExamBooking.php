<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingExamBooking extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'student_id', 'enrolment_id', 'kind', 'reference',
        'scheduled_on', 'scheduled_time', 'location', 'status', 'score', 'notes', 'created_by',
        'licence_category', 'examiner', 'instructor_id', 'attempt_number', 'practical', 'recommendations',
        'retake_recommended', 'eligibility', 'override_reason', 'notified_at', 'started_at',
        'completed_at', 'fee_amount', 'invoice_id',
    ];

    protected $casts = [
        'scheduled_on' => 'date',
        'score' => 'decimal:2',
        'attempt_number' => 'integer',
        'practical' => 'array',
        'eligibility' => 'array',
        'retake_recommended' => 'boolean',
        'notified_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'fee_amount' => 'decimal:2',
    ];

    protected $appends = ['payment_status'];

    protected function paymentStatus(): Attribute
    {
        return Attribute::get(function () {
            if ((float) $this->fee_amount <= 0) {
                return 'free';
            }

            return $this->invoice?->status === 'paid' ? 'paid' : 'outstanding';
        });
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(DrivingStudent::class, 'student_id');
    }

    public function enrolment(): BelongsTo
    {
        return $this->belongsTo(DrivingEnrolment::class, 'enrolment_id');
    }

    public function instructor(): BelongsTo
    {
        return $this->belongsTo(DrivingInstructor::class, 'instructor_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(DrivingInvoice::class, 'invoice_id');
    }
}
