<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Services\Auth\UserAccessService;
use Illuminate\Http\Request;

class ProductBatchTracking
{
    public function requiredForRequest(Request $request): bool
    {
        $user = $request->user();
        $orgId = $user ? (int) app(UserAccessService::class)->organizationId($user, $request) : 0;
        $productCode = $request->input('product_code');
        if ($orgId <= 0 || ! is_string($productCode) || $productCode === '') {
            return true;
        }

        $product = Product::query()
            ->where('organization_id', $orgId)
            ->where('product_code', $productCode)
            ->first();

        return (bool) ($product?->track_batch_expiry ?? true);
    }
}
