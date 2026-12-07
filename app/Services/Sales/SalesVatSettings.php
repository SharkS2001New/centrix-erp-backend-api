<?php

namespace App\Services\Sales;

/**
 * Organization-wide VAT / tax switch for sales, hospitality, and purchasing.
 *
 * Default is enabled (missing key = on). When disabled, new line VAT amounts
 * are forced to 0 and client capabilities hide VAT chrome on receipts/invoices.
 */
final class SalesVatSettings
{
    /**
     * @param  array<string, mixed>  $mergedSales
     */
    public static function enabled(array $mergedSales): bool
    {
        if (! array_key_exists('enable_vat', $mergedSales)) {
            return true;
        }

        $value = $mergedSales['enable_vat'];
        if (is_bool($value)) {
            return $value;
        }

        $normalized = strtolower(trim((string) $value));

        return ! in_array($normalized, ['0', 'false', 'off', 'no'], true);
    }

    /**
     * @param  array<string, mixed>  $mergedSales
     * @return array<string, mixed>
     */
    public static function applyCapabilityOverrides(array $mergedSales): array
    {
        $enabled = self::enabled($mergedSales);
        $mergedSales['enable_vat'] = $enabled;

        if (! $enabled) {
            $mergedSales['show_invoice_vat_details'] = false;
            $mergedSales['show_proforma_vat_note'] = false;
        }

        return $mergedSales;
    }
}
