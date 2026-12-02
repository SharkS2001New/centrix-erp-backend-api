<?php

namespace App\Services\Sales;

use App\Models\Organization;
use App\Models\Product;
use App\Models\RetailPackageSetting;
use App\Models\Uom;
use Illuminate\Validation\ValidationException;

class RetailPackageQuantityService
{
    public function isEnabledForOrganization(Product $product): bool
    {
        $organization = Organization::query()
            ->select('module_settings')
            ->find((int) $product->organization_id);

        return filter_var(
            data_get($organization?->module_settings, 'sales.enable_retail_package_selling', false),
            FILTER_VALIDATE_BOOLEAN,
        );
    }

    /**
     * @return list<array{unit: string, label: string, units_per_package: float}>
     */
    public function optionsForUnit(Uom $unit, bool $packagesOnly = false): array
    {
        $options = [];
        if (! $packagesOnly) {
            $options[] = [
                'unit' => 'small',
                'label' => $this->smallLabel($unit),
                'units_per_package' => 1.0,
            ];
        }

        $conversion = max(1.0, (float) ($unit->conversion_factor ?? 1));
        $usesSmallPackaging = ($unit->uses_small_packaging ?? true) !== false;
        $middleLabel = trim((string) ($unit->middle_packaging_label ?? ''));
        if ($middleLabel !== '') {
            $middleFactor = $usesSmallPackaging
                ? $this->resolvedMiddleFactor($unit->middle_factor, $conversion)
                : 1.0;
            if ($middleFactor > 0) {
                $options[] = [
                    'unit' => 'middle',
                    'label' => $middleLabel,
                    'units_per_package' => $middleFactor,
                ];
            }
        }

        if ($conversion > 1) {
            $label = trim((string) ($unit->full_name ?? ''));
            if ($label === '') {
                $label = trim((string) ($unit->uom_type ?? 'pack'));
            }
            $options[] = [
                'unit' => 'full',
                'label' => $label,
                'units_per_package' => $conversion,
            ];
        }

        return $options;
    }

    /**
     * @return array{quantity: float, retail_measure_level: ?string, uom: string}
     */
    public function normalizeInput(
        Product $product,
        float $quantity,
        ?string $selectedUnit,
        bool $isRetailLine,
    ): array {
        $selectedUnit = strtolower(trim((string) $selectedUnit));
        if ($selectedUnit === '') {
            return [
                'quantity' => $quantity,
                'retail_measure_level' => null,
                'uom' => '',
            ];
        }

        if (! $this->isEnabledForOrganization($product)) {
            throw ValidationException::withMessages([
                'retail_quantity_unit' => ['Retail package selling is not enabled for this organization.'],
            ]);
        }

        $setting = RetailPackageSetting::query()
            ->where('organization_id', $product->organization_id)
            ->where('product_id', $product->id)
            ->first();
        if (! $setting) {
            throw ValidationException::withMessages([
                'retail_quantity_unit' => ['Retail package settings are not configured for this product.'],
            ]);
        }
        if (! $product->sell_on_retail || $product->sell_by_amount || $product->track_imei) {
            throw ValidationException::withMessages([
                'retail_quantity_unit' => [
                    'Package quantity selection requires a non-serialized retail product that is not sold by amount.',
                ],
            ]);
        }
        if (! $isRetailLine) {
            throw ValidationException::withMessages([
                'retail_quantity_unit' => ['Package quantity selection is only available for retail lines.'],
            ]);
        }

        $product->loadMissing('unit');
        $unit = $product->unit;
        if (! $unit) {
            throw ValidationException::withMessages([
                'retail_quantity_unit' => ['This product has no unit configured for package quantity selection.'],
            ]);
        }

        $packagesOnly = (bool) $setting->sell_retail_packages_only;
        $options = $this->optionsForUnit($unit, $packagesOnly);
        if (! collect($options)->contains(
            fn (array $option): bool => $option['unit'] !== 'small' && $option['units_per_package'] > 1,
        )) {
            throw ValidationException::withMessages([
                'retail_quantity_unit' => ['Configure a package larger than one unit before using package quantity selection.'],
            ]);
        }
        $option = collect($options)->firstWhere('unit', $selectedUnit);
        if ($option === null) {
            throw ValidationException::withMessages([
                'retail_quantity_unit' => ['The selected package unit is not configured for this product.'],
            ]);
        }

        return [
            'quantity' => round($quantity * $option['units_per_package'], 4),
            'retail_measure_level' => in_array($selectedUnit, ['middle', 'full'], true)
                ? $selectedUnit
                : null,
            'uom' => $option['label'],
        ];
    }

    public function entryQuantityFromBase(
        float $baseQuantity,
        Product $product,
        ?string $measureLevel,
    ): ?float {
        if (! in_array($measureLevel, ['middle', 'full'], true)) {
            return null;
        }

        $product->loadMissing('unit');
        $unit = $product->unit;
        if (! $unit) {
            return null;
        }

        $conversion = max(1.0, (float) ($unit->conversion_factor ?? 1));
        if ($measureLevel === 'full') {
            $factor = $conversion > 1 ? $conversion : 0;
        } else {
            $hasMiddle = trim((string) ($unit->middle_packaging_label ?? '')) !== ''
                && (
                    (float) ($unit->middle_factor ?? 0) > 1
                    || (! (bool) ($unit->uses_small_packaging ?? true) && $conversion > 1)
                );
            $factor = $hasMiddle
                ? (($unit->uses_small_packaging ?? true)
                    ? $this->resolvedMiddleFactor($unit->middle_factor, $conversion)
                    : 1.0)
                : 0;
        }

        return $factor > 0 ? round($baseQuantity / $factor, 4) : null;
    }

    public function assertCanEnable(Product $product): void
    {
        if (! $product->sell_on_retail || $product->sell_by_amount || $product->track_imei) {
            throw ValidationException::withMessages([
                'enable_retail_package_quantity_selection' => [
                    'Package quantity selection requires a non-serialized retail product that is not sold by amount.',
                ],
            ]);
        }

        $product->loadMissing('unit');
        $unit = $product->unit;
        if (! $unit || ! collect($this->optionsForUnit($unit))->contains(
            fn (array $option): bool => $option['unit'] !== 'small' && $option['units_per_package'] > 1,
        )) {
            throw ValidationException::withMessages([
                'enable_retail_package_quantity_selection' => [
                    'Configure a middle or full package larger than one base unit before enabling package quantity selection.',
                ],
            ]);
        }
    }

    protected function smallLabel(Uom $unit): string
    {
        return trim((string) ($unit->small_packaging_label ?? ''))
            ?: (trim((string) ($unit->measure_name ?? '')) ?: trim((string) ($unit->uom_type ?? 'unit')));
    }

    protected function resolvedMiddleFactor(mixed $middleFactor, float $conversion): float
    {
        $middle = (float) ($middleFactor ?? 0);
        if ($middle > 1) {
            return $middle;
        }

        return $conversion >= 2 ? $conversion / 2 : 1.0;
    }
}
