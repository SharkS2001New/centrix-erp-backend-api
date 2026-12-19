<?php

namespace App\Services\Sales;

use App\Models\SaleItem;

class ServiceMaterialUsageResolver
{
    /**
     * @param  iterable<object>  $configuredComponents
     * @return array<string, float>
     */
    public function forSaleItem(SaleItem $item, iterable $configuredComponents): array
    {
        $usageByCode = [];
        if (is_array($item->service_components_used)) {
            foreach ($item->service_components_used as $usage) {
                $code = strtolower(trim((string) ($usage['product_code'] ?? '')));
                $quantity = $usage['quantity'] ?? null;
                if (
                    $code === ''
                    || array_key_exists($code, $usageByCode)
                    || ! is_numeric($quantity)
                    || ! is_finite((float) $quantity)
                    || (float) $quantity < 0
                ) {
                    throw new \RuntimeException(
                        'Recorded service material usage no longer matches the configured service materials.',
                    );
                }
                $usageByCode[$code] = (float) $quantity;
            }

            return $usageByCode;
        }

        foreach ($configuredComponents as $component) {
            $code = strtolower(trim((string) $component->component_product_code));
            $usageByCode[$code] = (float) $component->quantity;
        }

        return $usageByCode;
    }
}
