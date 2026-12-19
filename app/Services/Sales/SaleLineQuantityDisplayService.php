<?php

namespace App\Services\Sales;

use App\Models\Product;
use App\Models\RetailPackageSetting;
use App\Models\Uom;
use App\Services\Erp\GeneralSettingsResolver;

/**
 * Display quantities for cart and order lines — mirrors web pos-line.js / mobile pos_line.dart.
 * Stored quantity is always in base (smallest) UOM; display uses entry units for wholesale packs.
 */
class SaleLineQuantityDisplayService
{
    /** @var array<string, int> */
    private array $quantityDecimalPlacesByOrganization = [];

    public function entryQtyFromBase(
        float $baseQty,
        Product $product,
        bool $isRetailLine,
        ?string $retailMeasureLevel = null,
    ): float
    {
        $unit = $this->productUnit($product);
        $factor = max(1.0, (float) ($unit?->conversion_factor ?? 1));
        $selectedPackageQty = app(RetailPackageQuantityService::class)
            ->entryQuantityFromBase($baseQty, $product, $retailMeasureLevel);
        if ($selectedPackageQty !== null) {
            return $selectedPackageQty;
        }

        $rps = $product->exists
            ? app(RetailPackageSettingRepository::class)->forProduct($product)
            : null;

        if ($isRetailLine && $this->productHasRetailTiers($rps)) {
            return $baseQty;
        }

        if ($factor > 1 && ! $isRetailLine) {
            return round($baseQty / $factor, 4);
        }

        return $baseQty;
    }

    public function formatLineQtyDisplay(
        float $baseQty,
        Product $product,
        bool $isRetailLine,
        ?string $uomLabel = null,
        ?string $retailMeasureLevel = null,
        ?float $entryQty = null,
    ): string {
        if ((bool) $product->sell_by_amount) {
            $unit = $this->productUnit($product);
            $smallLabel = strtolower($unit ? $this->smallPackagingLabel($unit) : 'ml');
            $isLiter = in_array($smallLabel, ['l', 'litre', 'litres', 'liter', 'liters'], true);
            $isMilliliter = in_array(
                $smallLabel,
                ['ml', 'millilitre', 'millilitres', 'milliliter', 'milliliters'],
                true,
            );
            $entryQty = $isLiter
                ? $baseQty * 1000
                : $baseQty;
            $label = $isLiter || $isMilliliter ? 'ml' : $this->smallPackagingLabel($unit);
        } else {
            $entryQty ??= $this->entryQtyFromBase(
                $baseQty,
                $product,
                $isRetailLine,
                $retailMeasureLevel,
            );
            $label = trim((string) $uomLabel);
            if ($label === '') {
                $label = $this->defaultLineUomLabel($product, $isRetailLine);
            }
        }

        return trim($this->formatDisplayQty($entryQty, $product).' '.$label);
    }

    public function displayUnitPrice(
        float $baseQty,
        float $lineAmount,
        Product $product,
        bool $isRetailLine,
        float $discountGiven = 0.0,
        ?float $sellingPricePerBase = null,
        ?float $storedDisplayUnitPrice = null,
        ?float $entryQty = null,
        ?string $retailMeasureLevel = null,
    ): float {
        $entryQty ??= $this->entryQtyFromBase(
            $baseQty,
            $product,
            $isRetailLine,
            $retailMeasureLevel,
        );
        if ($entryQty <= 0) {
            return 0.0;
        }

        // Always reverse from the priced line total so mobile route markup (and retail
        // tier add-ons) that live on the amount — not the catalog unit — show correctly.
        // Whole KES: matches Sales & Orders / Edit Order (no decimals).
        $gross = $lineAmount + max(0.0, $discountGiven);
        if ($gross > 0.0001) {
            if ((bool) $product->sell_by_amount) {
                return round($gross / $entryQty, 4);
            }

            return (float) (int) round($gross / $entryQty);
        }

        if ($storedDisplayUnitPrice !== null && $storedDisplayUnitPrice > 0) {
            if ((bool) $product->sell_by_amount) {
                return round($storedDisplayUnitPrice, 4);
            }

            return (float) (int) round($storedDisplayUnitPrice);
        }

        $catalogPack = (float) ($product->unit_price ?? 0);
        if ($catalogPack > 0) {
            return (float) (int) round($catalogPack);
        }

        $perBase = $sellingPricePerBase;
        if ($perBase === null || $perBase < 0) {
            return 0.0;
        }

        if ((bool) $product->sell_by_amount) {
            return round($perBase * ($baseQty / $entryQty), 4);
        }

        return (float) (int) round($perBase * ($baseQty / $entryQty));
    }

    /** Cashier-facing discount per display/pack unit (matches POS per-unit discount input). */
    public function displayDiscountPerUnit(
        float $baseQty,
        float $discountGiven,
        Product $product,
        bool $isRetailLine,
        ?float $entryQty = null,
    ): float {
        $entryQty ??= $this->entryQtyFromBase($baseQty, $product, $isRetailLine);
        if ($entryQty <= 0) {
            return 0.0;
        }

        return round(max(0.0, $discountGiven) / $entryQty, 4);
    }

    public function displayLineAmount(
        float $baseQty,
        float $lineAmount,
        Product $product,
        bool $isRetailLine,
        float $discountGiven = 0.0,
        ?float $sellingPricePerBase = null,
    ): float {
        return round($lineAmount, 2);
    }

    public function catalogDisplayUnitPrice(
        Product $product,
        bool $isRetailLine,
        ?float $sellingPricePerBase = null,
    ): float {
        $catalogBase = (float) ($product->unit_price ?? 0);

        if ($catalogBase > 0) {
            return round($catalogBase, 2);
        }

        $perBase = $sellingPricePerBase ?? 0.0;
        if ($perBase > 0) {
            return round($perBase, 2);
        }

        return 0.0;
    }

    protected function defaultLineUomLabel(Product $product, bool $isRetailLine): string
    {
        $uom = $this->productUnit($product);
        if (! $uom) {
            return 'units';
        }

        if ($this->usesSmallPackaging($uom) === false) {
            return $this->fullPackageLabel($uom);
        }

        if ($isRetailLine) {
            return $this->smallPackagingLabel($uom);
        }

        if ((float) $uom->conversion_factor > 1) {
            return $this->fullPackageLabel($uom);
        }

        return $this->smallPackagingLabel($uom);
    }

    protected function productHasRetailTiers(?RetailPackageSetting $rps): bool
    {
        if (! $rps) {
            return false;
        }

        $raw = $rps->pricing_tiers;
        if (is_array($raw) && $raw !== []) {
            return true;
        }

        return (float) ($rps->max_qty_measure ?? 0) > 0;
    }

    protected function smallPackagingLabel(Uom $uom): string
    {
        $explicit = trim((string) ($uom->small_packaging_label ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }

        return trim((string) ($uom->measure_name ?? 'units')) ?: 'units';
    }

    protected function fullPackageLabel(Uom $uom): string
    {
        $name = trim((string) ($uom->full_name ?? ''));
        if ($name !== '') {
            return $name;
        }

        $middle = trim((string) ($uom->middle_packaging_label ?? ''));

        return $middle !== '' ? $middle : 'pack';
    }

    protected function usesSmallPackaging(Uom $uom): bool
    {
        return ($uom->uses_small_packaging ?? true) !== false;
    }

    protected function quantityDecimalPlaces(Product $product): int
    {
        $organizationId = $product->organization_id;
        $cacheKey = $organizationId === null ? 'default' : (string) $organizationId;
        if (! array_key_exists($cacheKey, $this->quantityDecimalPlacesByOrganization)) {
            if ($organizationId === null) {
                $this->quantityDecimalPlacesByOrganization[$cacheKey] = 3;
            } else {
                $settings = GeneralSettingsResolver::forOrganizationId((int) $organizationId);
                $this->quantityDecimalPlacesByOrganization[$cacheKey] = (int) ($settings['decimal_places'] ?? 2);
            }
        }

        return $this->quantityDecimalPlacesByOrganization[$cacheKey];
    }

    protected function formatDisplayQty(float $qty, Product $product): string
    {
        $decimals = $this->quantityDecimalPlaces($product);
        $formatted = number_format($qty, $decimals, '.', ',');
        if ($decimals > 0) {
            $formatted = rtrim(rtrim($formatted, '0'), '.');
        }

        return $formatted === '' ? '0' : $formatted;
    }

    protected function productUnit(Product $product): ?Uom
    {
        if ($product->relationLoaded('unit')) {
            return $product->unit;
        }

        if ($product->exists) {
            $product->loadMissing('unit');
        }

        return $product->unit;
    }
}
