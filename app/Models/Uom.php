<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Uom extends Model
{
    use HasFactory;

    protected $table = 'uoms';
    public $timestamps = false;
    protected $fillable = [
        'conversion_factor', 'full_name', 'measure_name', 'small_packaging_label',
        'middle_packaging_label', 'middle_factor', 'uses_small_packaging', 'uom_type', 'is_base_unit', 'is_active',
        'organization_id', 'created_by', 'deleted_by', 'deleted_at',
    ];
    protected $casts = [
        'is_active' => 'boolean',
        'uses_small_packaging' => 'boolean',
        'deleted_at' => 'datetime',
    ];

    public function isLiquidMeasure(): bool
    {
        $labels = [
            $this->small_packaging_label,
            $this->measure_name,
            $this->uom_type,
        ];
        $liquidUnits = [
            'ml', 'millilitre', 'millilitres', 'milliliter', 'milliliters',
            'l', 'litre', 'litres', 'liter', 'liters',
            'cl', 'centilitre', 'centilitres', 'centiliter', 'centiliters',
            'cc', 'cubiccentimetre', 'cubiccentimetres', 'cubiccentimeter', 'cubiccentimeters',
            'floz', 'fluidounce', 'fluidounces', 'gal', 'gallon', 'gallons',
        ];

        foreach ($labels as $label) {
            $normalized = strtolower((string) preg_replace('/[^a-z]/i', '', (string) $label));
            if (in_array($normalized, $liquidUnits, true)) {
                return true;
            }
        }

        return false;
    }
}
