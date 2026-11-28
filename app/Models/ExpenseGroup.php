<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ExpenseGroup extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'expense_groups';

    public $timestamps = false;

    protected $fillable = [
        'group_name',
        'organization_id',
    ];
}
