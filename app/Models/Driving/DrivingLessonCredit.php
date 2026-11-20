<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingLessonCredit extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'student_id', 'enrolment_id', 'lesson_id', 'invoice_id',
        'kind', 'lesson_type', 'quantity', 'unit_price', 'amount', 'occurred_on', 'notes', 'created_by',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_price' => 'decimal:2',
        'amount' => 'decimal:2',
        'occurred_on' => 'date',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(DrivingStudent::class, 'student_id');
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(DrivingLesson::class, 'lesson_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(DrivingInvoice::class, 'invoice_id');
    }
}
