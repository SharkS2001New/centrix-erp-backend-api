<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;

class PaymentMethod extends Model
{
    use HasFactory;
    protected $table = 'payment_methods';
    public $timestamps = false;
    protected $fillable = [
        'method_name',
        'method_code',
        'requires_reference',
        'is_active',
        'organization_id',
        'branch_id',
    ];
    protected $casts = [
        'requires_reference' => 'boolean',
        'is_active' => 'boolean',
        'branch_id' => 'integer',
    ];

    public function scopeForBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->where(function (Builder $available) use ($branchId) {
            $available->whereNull('branch_id');
            if ($branchId !== null) {
                $available->orWhere('branch_id', $branchId);
            }
        });
    }

    public function isAvailableAtBranch(?int $branchId): bool
    {
        return $this->branch_id === null || (int) $this->branch_id === $branchId;
    }
}
