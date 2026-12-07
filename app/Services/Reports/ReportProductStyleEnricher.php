<?php

namespace App\Services\Reports;

use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Attach style_code / size_label onto report rows that only carry product_code.
 * Additive — does not rewrite product_name (UI appends "· Size X" when size is present).
 */
class ReportProductStyleEnricher
{
    /**
     * @param  list<array<string, mixed>|object>  $rows
     * @return list<array<string, mixed>|object>
     */
    public function enrichRows(array $rows, int $organizationId): array
    {
        if ($rows === [] || $organizationId <= 0) {
            return $rows;
        }

        $codes = [];
        foreach ($rows as $row) {
            $code = $this->productCodeFromRow($row);
            if ($code !== '') {
                $codes[$code] = true;
            }
        }

        if ($codes === []) {
            return $rows;
        }

        /** @var Collection<string, Product> $byCode */
        $byCode = Product::query()
            ->where('organization_id', $organizationId)
            ->whereIn('product_code', array_keys($codes))
            ->get(['product_code', 'style_code', 'size_label'])
            ->keyBy(fn (Product $product) => (string) $product->product_code);

        foreach ($rows as $index => $row) {
            $code = $this->productCodeFromRow($row);
            if ($code === '') {
                continue;
            }
            $product = $byCode->get($code);
            if ($product === null) {
                continue;
            }

            $styleCode = trim((string) ($product->style_code ?? ''));
            $sizeLabel = trim((string) ($product->size_label ?? ''));
            if ($styleCode === '' && $sizeLabel === '') {
                continue;
            }

            if (is_array($row)) {
                if ($styleCode !== '' && ! array_key_exists('style_code', $row)) {
                    $row['style_code'] = $styleCode;
                } elseif ($styleCode !== '' && trim((string) ($row['style_code'] ?? '')) === '') {
                    $row['style_code'] = $styleCode;
                }
                if ($sizeLabel !== '' && ! array_key_exists('size_label', $row)) {
                    $row['size_label'] = $sizeLabel;
                } elseif ($sizeLabel !== '' && trim((string) ($row['size_label'] ?? '')) === '') {
                    $row['size_label'] = $sizeLabel;
                }
                $rows[$index] = $row;
            } else {
                if ($styleCode !== '' && trim((string) ($row->style_code ?? '')) === '') {
                    $row->style_code = $styleCode;
                }
                if ($sizeLabel !== '' && trim((string) ($row->size_label ?? '')) === '') {
                    $row->size_label = $sizeLabel;
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function enrichPayload(array $payload, int $organizationId): array
    {
        if ($organizationId <= 0 || ! isset($payload['data']) || ! is_array($payload['data'])) {
            return $payload;
        }

        $payload['data'] = $this->enrichRows($payload['data'], $organizationId);

        return $payload;
    }

    protected function productCodeFromRow(array|object $row): string
    {
        if (is_array($row)) {
            return trim((string) ($row['product_code'] ?? ''));
        }

        return trim((string) ($row->product_code ?? ''));
    }
}
