<?php

namespace App\Models\Driving;

use App\Models\Driving\Concerns\HasBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrivingSkillRating extends Model
{
    use HasBranch;

    protected $fillable = [
        'organization_id', 'branch_id', 'lesson_id', 'student_id', 'instructor_id',
        'rated_on', 'vehicle_control', 'observation', 'manoeuvres', 'road_craft',
        'confidence', 'overall', 'notes',
    ];

    protected $casts = [
        'rated_on' => 'date',
        'vehicle_control' => 'integer',
        'observation' => 'integer',
        'manoeuvres' => 'integer',
        'road_craft' => 'integer',
        'confidence' => 'integer',
        'overall' => 'integer',
    ];

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(DrivingLesson::class, 'lesson_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(DrivingStudent::class, 'student_id');
    }

    public function instructor(): BelongsTo
    {
        return $this->belongsTo(DrivingInstructor::class, 'instructor_id');
    }
}
