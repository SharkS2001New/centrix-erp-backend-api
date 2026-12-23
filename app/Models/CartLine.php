<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class CartLine extends Model
{
    use HasFactory;

    protected $table = 'cart_lines';
    public $timestamps = false;
    protected $fillable = [
        'cart_id', 'product_code', 'product_name', 'unit_price', 'display_unit_price', 'quantity', 'uom',
        'product_vat', 'amount', 'discount_given', 'on_wholesale_retail', 'line_no', 'update_code',
        'mixture_group_id', 'mixture_group_label', 'serial_unit_id',
        'retail_measure_level', 'price_basis',         'service_laborer_employee_id', 'service_laborer_id',
        'service_casual_assignments',
        'service_components_used', 'service_expenses',
    ];

    protected $casts = [
        'service_components_used' => 'array',
        'service_expenses' => 'array',
        'service_casual_assignments' => 'array',
    ];

    public function cart()
    {
        return $this->belongsTo(TemporaryCart::class, 'cart_id');
    }

    public function serialUnit()
    {
        return $this->belongsTo(SerializedInventoryUnit::class, 'serial_unit_id');
    }
}
