<?php
namespace App\Models;

use App\Models\Relations\BelongsToProductByOrganization;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class RetailPackageSetting extends Model
{
    use HasFactory;

    protected $table = 'retail_package_settings';
    public $timestamps = false;
    protected $fillable = [
        'product_code', 'organization_id', 'product_id', 'max_qty_measure', 'markup_price', 'min_uom_measure',
        'wholesale_qty_measure', 'wholesale_markup_price', 'max_uom_measure',
        'pricing_tiers', 'sell_retail_packages_only', 'enable_retail_package_quantity_selection',
    ];

    protected $hidden = [
        'product_id',
        'backfill_source_id',
    ];

    protected $casts = [
        'pricing_tiers' => 'array',
        'sell_retail_packages_only' => 'boolean',
        'enable_retail_package_quantity_selection' => 'boolean',
    ];

    public function product(): BelongsToProductByOrganization
    {
        $product = $this->newRelatedInstance(Product::class);

        return new BelongsToProductByOrganization(
            $product->newQuery(),
            $this,
            'product_id',
            'id',
            'product',
        );
    }
}
