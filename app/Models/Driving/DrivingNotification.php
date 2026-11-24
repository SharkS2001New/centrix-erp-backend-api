<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingNotification extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'student_id', 'subject_type', 'subject_id', 'template',
        'channel', 'status', 'sent_at', 'body',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(DrivingStudent::class, 'student_id');
    }
}
