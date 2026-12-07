<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class AttendanceMobileDevice extends Model
{
    use HasFactory;

    protected $table = 'attendance_mobile_devices';

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    protected $fillable = [
        'organization_id',
        'branch_id',
        'device_identifier',
        'device_label',
        'platform',
        'is_active',
        'registered_by',
        'device_secret_hash',
        'device_secret_previous_hash',
        'device_secret_rotated_at',
        'pairing_code_hash',
        'pairing_code_expires_at',
    ];

    protected $hidden = [
        'device_secret_hash',
        'device_secret_previous_hash',
        'pairing_code_hash',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'created_at' => 'datetime',
        'device_secret_rotated_at' => 'datetime',
        'pairing_code_expires_at' => 'datetime',
    ];

    public function organization()
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function registeredByUser()
    {
        return $this->belongsTo(User::class, 'registered_by')->withTrashed();
    }

    public function isSecretBound(): bool
    {
        return is_string($this->device_secret_hash) && $this->device_secret_hash !== '';
    }

    public function hasPendingPairing(): bool
    {
        if (! is_string($this->pairing_code_hash) || $this->pairing_code_hash === '') {
            return false;
        }

        if ($this->pairing_code_expires_at === null) {
            return true;
        }

        return $this->pairing_code_expires_at->isFuture();
    }
}
