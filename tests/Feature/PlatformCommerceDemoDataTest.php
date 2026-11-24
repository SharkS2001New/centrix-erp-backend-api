<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CurrentStock;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Organization;
use App\Models\Product;
use App\Models\RouteModel;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Platform\PlatformDemoDataService;
use App\Services\Sales\OrderNumberAllocator;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class PlatformCommerceDemoDataTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_all_commerce_profiles_generate_reusable_sample_products_with_images_and_stock(): void
    {
        Storage::fake('public');

        $org = Organization::query()->where('company_code', 'DEMO')->firstOrFail();
        $branch = Branch::query()->where('organization_id', $org->id)->firstOrFail();
        User::query()->where('organization_id', $org->id)->where('is_admin', true)->firstOrFail();
        $service = app(PlatformDemoDataService::class);

        $allocator = app(OrderNumberAllocator::class);

        foreach (['small_shop', 'wholesale_retail', 'supermarket', 'distribution', 'custom'] as $profile) {
            $org->deployment_profile = $profile;
            $org->save();

            // Watermark before seeding: the demo sales must consume a contiguous
            // block reserved through the allocator starting right after it — not
            // numbers derived from MAX(order_num). Each reseed removes the prior
            // demo sales (removeForOrganization) but the watermark only ever rises,
            // so each profile's new block starts above every earlier number.
            $watermarkBefore = $allocator->peekNextForOrganization((int) $org->id) - 1;

            $result = $service->seedOrganization($org->fresh());

            $expectedSales = in_array($profile, ['distribution', 'wholesale_retail'], true) ? 5 : 3;
            $this->assertSame($expectedSales, $result['sales']);

            $demoOrderNums = Sale::query()
                ->where('organization_id', $org->id)
                ->where('fulfillment_meta->platform_demo', true)
                ->orderBy('order_num')
                ->pluck('order_num')
                ->map(fn ($n) => (int) $n)
                ->all();

            $this->assertSame(
                range($watermarkBefore + 1, $watermarkBefore + $expectedSales),
                $demoOrderNums,
                "Commerce demo sales for {$profile} must use the reserved allocator block.",
            );
            // The next allocation starts after the whole reserved block.
            $this->assertSame(
                $watermarkBefore + $expectedSales + 1,
                $allocator->peekNextForOrganization((int) $org->id),
            );

            $this->assertSame($profile, $result['profile']);
            $this->assertSame(8, $result['products']);
            $this->assertSame(8, $result['images']);
            $this->assertSame(2, $result['suppliers']);
            $this->assertSame(3, $result['customers']);
            $this->assertGreaterThanOrEqual(3, $result['sales']);
            $this->assertSame(8, Product::query()
                ->where('organization_id', $org->id)
                ->where('product_code', 'like', 'DEMO-COM-'.$org->id.'-%')
                ->count());
            $this->assertSame(2, Supplier::query()
                ->where('organization_id', $org->id)
                ->where('supplier_code', 'like', 'DEMO-SUP-'.$org->id.'-%')
                ->count());
            $this->assertSame(3, Customer::query()
                ->where('organization_id', $org->id)
                ->whereIn('customer_num', [91001, 91002, 91003])
                ->count());
            $this->assertGreaterThanOrEqual(3, Sale::query()
                ->where('organization_id', $org->id)
                ->where('fulfillment_meta->platform_demo', true)
                ->count());

            $products = Product::query()
                ->where('organization_id', $org->id)
                ->where('product_code', 'like', 'DEMO-COM-'.$org->id.'-%')
                ->get();
            foreach ($products as $product) {
                $this->assertNotEmpty($product->image_path);
                $this->assertFalse(
                    (bool) filter_var($product->image_path, FILTER_VALIDATE_URL),
                    'Commerce demo photos should be stored on the public disk',
                );
                $this->assertTrue(Storage::disk('public')->exists($product->image_path));
                $imageUrl = (string) $product->image_url;
                $this->assertTrue(
                    str_contains($imageUrl, '/image/file') || str_contains($imageUrl, '/storage/'),
                    'Commerce demo photo URL should be a local file URL',
                );
                $this->assertStringContainsString('v='.$product->image_version, $imageUrl);
                $this->assertNotNull($product->supplier_id);
            }

            $this->assertSame(8, CurrentStock::query()
                ->whereIn('product_code', $result['product_codes'])
                ->where('branch_id', $branch->id)
                ->count());

            $wantsDistribution = in_array($profile, ['distribution', 'wholesale_retail'], true);
            $this->assertSame($wantsDistribution, (bool) $result['distribution']);
            if ($wantsDistribution) {
                $this->assertTrue(RouteModel::query()
                    ->where('organization_id', $org->id)
                    ->where('route_name', 'Demo city route')
                    ->exists());
                $this->assertTrue(Driver::query()
                    ->where('organization_id', $org->id)
                    ->where('driver_code', 'DEMO-DRV-'.$org->id)
                    ->exists());
                $this->assertTrue(Vehicle::query()
                    ->where('organization_id', $org->id)
                    ->where('vehicle_code', 'DEMO-VEH-'.$org->id)
                    ->exists());
                $this->assertGreaterThanOrEqual(5, $result['sales']);
            }
        }

        $service->clearOrganization($org->fresh());

        $this->assertSame(0, Product::query()
            ->where('organization_id', $org->id)
            ->where('product_code', 'like', 'DEMO-COM-'.$org->id.'-%')
            ->count());
        $this->assertSame(0, CurrentStock::query()
            ->where('branch_id', $branch->id)
            ->where('product_code', 'like', 'DEMO-COM-'.$org->id.'-%')
            ->count());
        $this->assertSame(0, Supplier::query()
            ->where('organization_id', $org->id)
            ->where('supplier_code', 'like', 'DEMO-SUP-'.$org->id.'-%')
            ->count());
        $this->assertSame(0, Customer::query()
            ->where('organization_id', $org->id)
            ->whereIn('customer_num', [91001, 91002, 91003])
            ->count());
        $this->assertSame(0, Sale::query()
            ->where('organization_id', $org->id)
            ->where('fulfillment_meta->platform_demo', true)
            ->count());
    }

    public function test_platform_demo_generation_seeds_retail_wholesale_and_distribution_accounts(): void
    {
        Storage::fake('public');

        $service = app(PlatformDemoDataService::class);
        $result = $service->generate();

        $accounts = collect($result['organizations'])->keyBy('company_code');
        foreach (['RETAIL', 'WHOLESALE', 'DISTRIB'] as $code) {
            $this->assertTrue($accounts->get($code)['present']);
        }

        $this->assertSame(8, Product::query()
            ->where('organization_id', Organization::query()->where('company_code', 'RETAIL')->value('id'))
            ->count());
        $this->assertSame(8, Product::query()
            ->where('organization_id', Organization::query()->where('company_code', 'WHOLESALE')->value('id'))
            ->count());
        $this->assertSame(8, Product::query()
            ->where('organization_id', Organization::query()->where('company_code', 'DISTRIB')->value('id'))
            ->count());

        $retailNames = Product::query()
            ->where('organization_id', Organization::query()->where('company_code', 'RETAIL')->value('id'))
            ->pluck('product_name');
        $this->assertContains('Premium rice 2kg', $retailNames);
        $this->assertNotContains('Fresh bananas (bunch)', $retailNames);

        $wholesaleNames = Product::query()
            ->where('organization_id', Organization::query()->where('company_code', 'WHOLESALE')->value('id'))
            ->pluck('product_name');
        $this->assertContains('Premium rice 25kg sack', $wholesaleNames);

        $distributionNames = Product::query()
            ->where('organization_id', Organization::query()->where('company_code', 'DISTRIB')->value('id'))
            ->pluck('product_name');
        $this->assertContains('Rice 2kg retail pack (carton)', $distributionNames);

        $supermarketOrg = Organization::query()->where('company_code', 'RETAIL')->firstOrFail();
        $supermarketOrg->deployment_profile = 'supermarket';
        $supermarketOrg->save();
        $service->seedOrganization($supermarketOrg->fresh());
        $supermarketNames = Product::query()
            ->where('organization_id', $supermarketOrg->id)
            ->where('product_code', 'like', 'DEMO-COM-'.$supermarketOrg->id.'-%')
            ->pluck('product_name');
        $this->assertContains('Fresh bananas (bunch)', $supermarketNames);
        $this->assertContains('Laundry bar soap 1kg', $supermarketNames);
        $this->assertNotContains('Premium rice 25kg sack', $supermarketNames);

        $service->rollback();
        $this->assertFalse($service->status()['loaded']);
    }
}
