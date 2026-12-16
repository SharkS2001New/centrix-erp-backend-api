<?php

namespace App\Models\Spa;

use Illuminate\Database\Eloquent\Model;

class SpaClientProfile extends Model
{
    protected $table = 'spa_client_profiles';

    protected $fillable = [
        'organization_id', 'customer_num', 'formula', 'allergies', 'notes', 'patch_tested_at',
    ];

    protected $casts = [
        'patch_tested_at' => 'datetime',
    ];
}
