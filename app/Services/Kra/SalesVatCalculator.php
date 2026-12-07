<?php

namespace App\Services\Kra;

/**
 * VAT helpers aligned with Kenya fiscal device conventions (LightStoresApp).
 * Line amounts are treated as VAT-inclusive when a rate applies.
 */
class SalesVatCalculator
{
    public static function vatRateFromProduct(?object $product, bool $vatEnabled = true): float
    {
        if (! $vatEnabled || ! $product) {
            return 0.0;
        }

        $vat = $product->vat ?? null;
        if ($vat && isset($vat->vat_percentage)) {
            return max(0, (float) $vat->vat_percentage);
        }

        return 0.0;
    }

    /** Extract VAT portion from a VAT-inclusive gross line amount. */
    public static function vatFromInclusiveGross(float $gross, float $vatRate, bool $vatEnabled = true): float
    {
        if (! $vatEnabled || $gross <= 0 || $vatRate <= 0) {
            return 0.0;
        }

        $net = $gross / (1 + ($vatRate / 100));

        return round(max(0, $gross - $net), 2);
    }

    /**
     * Resolve line VAT for a product using org VAT enablement.
     *
     * @param  array<string, mixed>  $mergedSales
     */
    public static function lineVatForProduct(float $gross, ?object $product, array $mergedSales = []): float
    {
        $enabled = $mergedSales === []
            ? true
            : \App\Services\Sales\SalesVatSettings::enabled($mergedSales);

        return self::vatFromInclusiveGross(
            $gross,
            self::vatRateFromProduct($product, $enabled),
            $enabled,
        );
    }

    public static function netFromInclusiveGross(float $gross, float $vatRate): float
    {
        if ($gross <= 0) {
            return 0.0;
        }

        if ($vatRate <= 0) {
            return round($gross, 2);
        }

        return round($gross / (1 + ($vatRate / 100)), 2);
    }

    /**
     * Split line totals into KRA VAT buckets (16% vs exempt).
     *
     * @param  iterable<int, array{amount: float, product_vat?: float, quantity?: float, product_name?: string}>  $items
        * @return array{vat16_net: float, vat16_value: float, vat8_net: float, vat8_value: float, exempt_net: float}
     */
    public static function summarizeForKra(iterable $items): array
    {
        $vat16Net = 0.0;
        $vat16Value = 0.0;
        $vatExemptNet = 0.0;
        $vat8Net = 0.0;
        $vat8Value = 0.0;

        foreach ($items as $item) {
            $amount = (float) ($item['amount'] ?? 0);
            $quantity = (float) ($item['quantity'] ?? 1);
            if ($amount <= 0) {
                continue;
            }

            $vatAmount = (float) ($item['product_vat'] ?? 0);

            if ($vatAmount > 0) {
                $netAmount = $amount - $vatAmount;
                if ($netAmount > 0) {
                    $vatRate = ($vatAmount / $netAmount) * 100;
                    if (abs($vatRate - 16) < 1) {
                        $netAmount = $amount / 1.16;
                        $vatAmount = $amount - $netAmount;
                    }
                } else {
                    $netAmount = $amount / 1.16;
                    $vatAmount = $amount - $netAmount;
                }

                $vat16Net += $netAmount;
                $vat16Value += $vatAmount;
            } else {
                $vatExemptNet += $amount;
            }

            unset($quantity);
        }

        return [
            'vat16_net' => round($vat16Net, 2),
            'vat16_value' => round($vat16Value, 2),
            'exempt_net' => round($vatExemptNet, 2),
        ];
    }

    /**
     * VAT split aligned with LightStores SendToKraAsync (product_vat > 0 => 16% bucket).
     *
     * @param  iterable<int, array{amount: float, product_vat?: float, quantity?: float, product_name?: string}>  $items
    * @return array{vat16_net: float, vat16_value: float, vat8_net: float, vat8_value: float, exempt_net: float}
     */
    public static function summarizeForLightStoresWorkflow(iterable $items): array
    {
        $vat16Net = 0.0;
        $vat16Value = 0.0;
        $vat8Net = 0.0;
        $vat8Value = 0.0;
        $vatExemptNet = 0.0;

        foreach ($items as $item) {
            $amount = (float) ($item['amount'] ?? 0);
            if ($amount <= 0) {
                continue;
            }

            $productVat = (float) ($item['product_vat'] ?? 0);

            $rate = (float) ($item['vat_rate'] ?? 0);
            if ($rate <= 0 && $productVat > 0 && $amount > $productVat) {
                $inferredRate = ($productVat / ($amount - $productVat)) * 100;
                $rate = abs($inferredRate - 8) < 1 ? 8 : 16;
            } elseif ($rate <= 0 && $productVat > 0) {
                $rate = 16;
            }
            if (abs($rate - 8) < 0.01) {
                $net = $amount / 1.08;
                $vat8Net += $net;
                $vat8Value += $amount - $net;
            } elseif ($rate > 0) {
                $net = $amount / 1.16;
                $vat16Net += $net;
                $vat16Value += $amount - $net;
            } else {
                $vatExemptNet += $amount;
            }
        }

        return [
            'vat16_net' => round($vat16Net, 2),
            'vat16_value' => round($vat16Value, 2),
            'vat8_net' => round($vat8Net, 2),
            'vat8_value' => round($vat8Value, 2),
            'exempt_net' => round($vatExemptNet, 2),
        ];
    }
}
