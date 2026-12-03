<?php

namespace App\Models;

use App\Models\Relations\BelongsToProductByOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HospitalityRecipe extends Model
{
    protected $table = 'hospitality_recipes';

    protected $fillable = [
        'organization_id',
        'branch_id',
        'menu_product_code',
        'deduct_mode',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function ingredients(): HasMany
    {
        return $this->hasMany(HospitalityRecipeIngredient::class, 'recipe_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function menuProduct(): BelongsToProductByOrganization
    {
        $product = $this->newRelatedInstance(Product::class);

        return new BelongsToProductByOrganization(
            $product->newQuery(),
            $this,
            'menu_product_code',
            'product_code',
            'menuProduct',
        );
    }
}
