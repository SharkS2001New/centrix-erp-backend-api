<?php
namespace App\Models;

use App\Models\Relations\BelongsToProductByParent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class SaleItem extends Model
{
    use HasFactory;

    protected $table = 'sale_items';
    public $timestamps = false;
    protected $fillable = [
        'sale_id', 'product_code', 'product_name', 'line_no', 'item_code', 'quantity', 'uom',
        'selling_price', 'display_unit_price', 'discount_given', 'product_vat', 'amount', 'on_wholesale_retail',
        'mixture_group_id', 'mixture_group_label', 'serial_unit_id',
        'retail_measure_level', 'price_basis', 'service_laborer_employee_id',
        'service_laborer_id', 'service_laborer_name',
        'service_casual_assignments',
        'service_components_used', 'service_expenses',
    ];

    protected $casts = [
        'service_components_used' => 'array',
        'service_expenses' => 'array',
        'service_casual_assignments' => 'array',
    ];

    public function product()
    {
        // Include soft-deleted catalogue rows so historical sales still resolve a name
        // when product_name was not snapshotted (legacy rows).
        $product = $this->newRelatedInstance(Product::class);

        return (new BelongsToProductByParent(
            $product->newQuery(),
            $this,
            'product_code',
            'product_code',
            'product',
            'sales',
            'sale_id',
        ))->withTrashed();
    }

    /**
     * Human-readable product label for receipts / KRA PLU lines.
     * Prefer the sale-line snapshot unless it is empty or identical to the SKU
     * (legacy rows often stored product_code as product_name).
     */
    public function resolvedProductName(): string
    {
        $code = trim((string) ($this->product_code ?? ''));
        $snap = trim((string) ($this->product_name ?? ''));
        if ($snap !== '' && ($code === '' || strcasecmp($snap, $code) !== 0)) {
            return $snap;
        }

        $fromProduct = trim((string) ($this->product?->product_name ?? ''));
        if ($fromProduct !== '') {
            return $fromProduct;
        }

        if ($snap !== '') {
            return $snap;
        }

        return $code !== '' ? $code : 'Product';
    }

    public function sale()
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function serialUnit()
    {
        return $this->belongsTo(SerializedInventoryUnit::class, 'serial_unit_id');
    }
}
