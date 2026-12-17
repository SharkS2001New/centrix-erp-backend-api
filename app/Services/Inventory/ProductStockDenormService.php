<?php

namespace App\Services\Inventory;

use App\Models\Product;
use Illuminate\Support\Facades\DB;

/**
 * Keeps products.stock_in_* aligned with current_stock for the correct branch context.
 */
class ProductStockDenormService
{
    public function syncFromCurrentStock(string $productCode, int $branchId): void
    {
        $row = DB::table('current_stock')
            ->where('product_code', $productCode)
            ->where('branch_id', $branchId)
            ->first();

        if (! $row) {
            return;
        }

        $orgId = (int) (DB::table('branches')->where('id', $branchId)->value('organization_id') ?? 0);
        if (! $orgId) {
            return;
        }

        $shop = (float) $row->shop_quantity;
        $store = (float) $row->store_quantity;

        // The branch catalogue row mirrors this branch only.
        Product::query()
            ->where('organization_id', $orgId)
            ->where('product_code', $productCode)
            ->where('branch_id', $branchId)
            ->update([
                'stock_in_shop' => $shop,
                'stock_in_store' => $store,
            ]);

        // The products list with no branch selected reads the organization row.
        // That row is the total on-hand, so a store receipt or stock take is
        // visible there and not only on the stock-take sheet.
        $totals = DB::table('current_stock')
            ->join('branches', 'branches.id', '=', 'current_stock.branch_id')
            ->where('branches.organization_id', $orgId)
            ->where('current_stock.product_code', $productCode)
            ->selectRaw('COALESCE(SUM(current_stock.shop_quantity), 0) as shop_quantity')
            ->selectRaw('COALESCE(SUM(current_stock.store_quantity), 0) as store_quantity')
            ->first();

        Product::query()
            ->where('organization_id', $orgId)
            ->where('product_code', $productCode)
            ->whereNull('branch_id')
            ->update([
                'stock_in_shop' => (float) ($totals->shop_quantity ?? $shop),
                'stock_in_store' => (float) ($totals->store_quantity ?? $store),
            ]);
    }
}
