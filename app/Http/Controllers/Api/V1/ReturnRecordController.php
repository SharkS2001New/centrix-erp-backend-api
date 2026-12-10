<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesInventory;
use App\Models\ReturnRecord;
use App\Models\Product;
use App\Support\OrganizationIdResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReturnRecordController extends BaseResourceController
{
    use HandlesInventory;

    protected function modelClass(): string
    {
        return ReturnRecord::class;
    }

    public function store(Request $request)
    {
        $validatedLocation = $request->validate([
            'stock_location' => 'nullable|in:shop,store',
        ]);
        $stockLocation = $validatedLocation['stock_location'] ?? 'shop';

        return DB::transaction(function () use ($request, $stockLocation) {
            $response = parent::store($request);
            $return = ReturnRecord::query()->findOrFail($response->getData()->id);
            $product = Product::query()
                ->where('organization_id', $return->organization_id)
                ->where('product_code', $return->product_code)
                ->first(['manage_stock']);

            if (! $product || $product->manage_stock) {
                $organizationId = (int) (
                    $return->organization_id
                    ?? OrganizationIdResolver::requireForBranch((int) $return->branch_id)
                );
                $this->postStockLedger($this->withProductUnitCost([
                    'branch_id' => $return->branch_id,
                    'product_code' => $return->product_code,
                    'stock_location' => $stockLocation,
                    'transaction_type' => 'RETURN',
                    'reference_type' => 'return',
                    'reference_id' => $return->id,
                    'quantity_change' => abs((float) $return->quantity),
                    'created_by' => $request->user()->id,
                    'sale_id' => $return->sale_id,
                ], $organizationId));
            }

            return $response;
        });
    }
}
