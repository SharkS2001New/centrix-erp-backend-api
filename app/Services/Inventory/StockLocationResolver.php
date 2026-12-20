<?php

namespace App\Services\Inventory;

final class StockLocationResolver
{
    /**
     * @param  array<string, mixed>  $salesSettings
     * @return list<string>
     */
    public static function availableLocations(array $salesSettings): array
    {
        if (array_key_exists('enable_store_stock', $salesSettings)) {
            return filter_var($salesSettings['enable_store_stock'], FILTER_VALIDATE_BOOLEAN)
                ? ['shop', 'store']
                : ['shop'];
        }

        return self::availableSaleLocations($salesSettings);
    }

    /**
     * @param  array<string, mixed>  $salesSettings
     * @return list<string>
     */
    public static function availableSaleLocations(array $salesSettings): array
    {
        if (! empty($salesSettings['retail_shop_wholesale_store_stock'])) {
            return ['shop', 'store'];
        }

        $allowShop = array_key_exists('allow_sell_from_shop', $salesSettings)
            ? (bool) $salesSettings['allow_sell_from_shop']
            : (bool) (config('erp.module_settings_defaults.sales.allow_sell_from_shop') ?? true);
        $allowStore = array_key_exists('allow_sell_from_store', $salesSettings)
            ? (bool) $salesSettings['allow_sell_from_store']
            : (bool) (config('erp.module_settings_defaults.sales.allow_sell_from_store') ?? false);

        if ($allowShop && $allowStore) {
            return ['shop', 'store'];
        }

        return $allowStore ? ['store'] : ['shop'];
    }

    /** @param  array<string, mixed>  $salesSettings */
    public static function singleLocation(array $salesSettings): ?string
    {
        $locations = self::availableLocations($salesSettings);

        return count($locations) === 1 ? $locations[0] : null;
    }

    /** @param  array<string, mixed>  $salesSettings */
    public static function defaultLocation(array $salesSettings, string $fallback = 'shop'): string
    {
        $locations = self::availableLocations($salesSettings);
        $single = count($locations) === 1 ? $locations[0] : null;

        if ($single !== null) {
            return $single;
        }

        return in_array($fallback, $locations, true) ? $fallback : $locations[0];
    }
}
