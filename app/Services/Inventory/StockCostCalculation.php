<?php

namespace App\Services\Inventory;

use App\Models\Product;
use Illuminate\Support\Facades\DB;

/**
 * Stock quantities in the ledger and current_stock are always base (smallest) units.
 * Catalogue cost prices ({@see Product::$last_cost_price}) are per purchase/package unit.
 *
 * Valuation: (base_qty / conversion_factor) × unit_cost
 */
class StockCostCalculation
{
    public static function normalizedConversionFactor(mixed $factor): float
    {
        $value = (float) ($factor ?? 1);

        return $value > 0 ? $value : 1.0;
    }

    public static function effectiveConversionFactor(
        mixed $factor,
        mixed $usesSmallPackaging = true,
        mixed $sellByAmount = false,
    ): float {
        if (
            ! filter_var($usesSmallPackaging ?? true, FILTER_VALIDATE_BOOLEAN)
            && ! filter_var($sellByAmount ?? false, FILTER_VALIDATE_BOOLEAN)
        ) {
            return 1.0;
        }

        return self::normalizedConversionFactor($factor);
    }

    public static function convertedQuantity(float $baseQuantity, mixed $conversionFactor): float
    {
        return $baseQuantity / self::normalizedConversionFactor($conversionFactor);
    }

    public static function lineCostFromBaseQuantity(float $baseQuantity, float $unitCostPerPackage, mixed $conversionFactor): float
    {
        return round(
            self::convertedQuantity($baseQuantity, $conversionFactor) * max(0, $unitCostPerPackage),
            2,
        );
    }

    public static function conversionFactorForOrganizationProduct(int $organizationId, string $productCode): float
    {
        $unit = DB::table('products as p')
            ->join('uoms as u', 'u.id', '=', 'p.unit_id')
            ->where('p.organization_id', $organizationId)
            ->where('p.product_code', $productCode)
            ->whereNull('p.deleted_at')
            ->first([
                'u.conversion_factor',
                'u.uses_small_packaging',
                'p.sell_by_amount',
            ]);

        return self::effectiveConversionFactor(
            $unit?->conversion_factor,
            $unit?->uses_small_packaging,
            $unit?->sell_by_amount,
        );
    }

    public static function conversionFactorForProduct(?Product $product): float
    {
        if (! $product) {
            return 1.0;
        }

        $product->loadMissing('unit');

        return self::effectiveConversionFactor(
            $product->unit?->conversion_factor,
            $product->unit?->uses_small_packaging,
            $product->sell_by_amount,
        );
    }

    public static function conversionFactorSqlExpression(
        string $uomAlias = 'u',
        ?string $productAlias = null,
    ): string {
        $factor = "GREATEST(COALESCE({$uomAlias}.conversion_factor, 1), 1)";
        if ($productAlias === null) {
            return $factor;
        }

        return "(CASE
            WHEN COALESCE({$uomAlias}.uses_small_packaging, 1) = 0
                AND COALESCE({$productAlias}.sell_by_amount, 0) = 0 THEN 1
            ELSE {$factor}
        END)";
    }

    public static function convertedQuantitySqlExpression(
        string $quantityExpression,
        string $uomAlias = 'u',
        ?string $productAlias = null,
    ): string {
        $factor = self::conversionFactorSqlExpression($uomAlias, $productAlias);

        return "(({$quantityExpression}) / {$factor})";
    }

    public static function costValueSqlExpression(
        string $quantityExpression,
        string $unitCostExpression,
        string $uomAlias = 'u',
        ?string $productAlias = null,
    ): string {
        $converted = self::convertedQuantitySqlExpression($quantityExpression, $uomAlias, $productAlias);

        // Ignore absurd costs / qty so SUM() cannot explode into scientific-notation KPIs.
        return "(CASE
            WHEN ({$unitCostExpression}) <= 0 THEN 0
            WHEN ({$unitCostExpression}) > 100000000 THEN 0
            WHEN ABS({$quantityExpression}) > 100000000000 THEN 0
            ELSE ({$converted} * ({$unitCostExpression}))
        END)";
    }
}
