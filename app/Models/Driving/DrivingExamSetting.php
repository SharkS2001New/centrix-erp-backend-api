<?php

namespace App\Models\Driving;

use Illuminate\Database\Eloquent\Model;

class DrivingExamSetting extends Model
{
    protected $fillable = [
        'organization_id', 'pass_mark', 'attempt_limit', 'retake_fee',
        'theory_fee', 'practical_fee', 'mock_fee',
        'eligibility', 'notifications', 'practical_template',
    ];

    protected $casts = [
        'pass_mark' => 'decimal:2',
        'retake_fee' => 'decimal:2',
        'theory_fee' => 'decimal:2',
        'practical_fee' => 'decimal:2',
        'mock_fee' => 'decimal:2',
        'attempt_limit' => 'integer',
        'eligibility' => 'array',
        'notifications' => 'array',
        'practical_template' => 'array',
    ];
}
