<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingStudentDocument extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'student_id', 'document_type', 'title', 'notes',
        'file_path', 'file_name', 'mime_type', 'file_size', 'uploaded_by',
    ];

    protected $casts = [
        'file_size' => 'integer',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(DrivingStudent::class, 'student_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
