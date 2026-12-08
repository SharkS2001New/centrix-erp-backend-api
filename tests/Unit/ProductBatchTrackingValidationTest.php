<?php

namespace Tests\Unit;

use App\Http\Requests\Inventory\StockAdjustRequest;
use App\Http\Requests\Inventory\StockReceiveRequest;
use App\Services\Inventory\ProductBatchTracking;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class ProductBatchTrackingValidationTest extends TestCase
{
    public function test_receipts_and_adjustments_follow_product_tracking_setting(): void
    {
        foreach ([true, false] as $tracked) {
            $this->app->instance(ProductBatchTracking::class, new class($tracked) extends ProductBatchTracking {
                public function __construct(private bool $tracked) {}

                public function requiredForRequest(Request $request): bool
                {
                    return $this->tracked;
                }
            });

            $requests = [
                new class extends StockReceiveRequest {
                    protected function batchTrackingEnabled(): bool
                    {
                        return true;
                    }
                },
                new class extends StockAdjustRequest {
                    protected function batchTrackingEnabled(): bool
                    {
                        return true;
                    }
                },
            ];
            foreach ($requests as $request) {
                $rules = $request->rules();
                $batchRules = [
                    'batch_no' => $rules['batch_no'],
                    'expiry_date' => $rules['expiry_date'],
                ];
                $withoutBatch = Validator::make([], $batchRules);
                $withBatch = Validator::make([
                    'batch_no' => 'LOT-1',
                    'expiry_date' => '2027-01-01',
                ], $batchRules);
                $this->assertSame($tracked, $withoutBatch->fails());
                $this->assertSame(! $tracked, $withBatch->fails());
            }
        }
    }
}
