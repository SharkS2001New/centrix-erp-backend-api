<?php

namespace Tests\Feature;

use App\Models\CurrentStock;
use App\Models\Category;
use App\Models\Organization;
use App\Models\PlatformSubscription;
use App\Models\Product;
use App\Models\SubCategory;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class MobileProductStockDisplayTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::where('username', 'admin')->first();
        if ($admin?->organization_id) {
            PlatformSubscription::query()->firstOrCreate(
                ['organization_id' => $admin->organization_id],
                [
                    'status' => 'active',
                    'current_period_start' => now()->subMonth()->toDateString(),
                    'current_period_end' => now()->addYear()->toDateString(),
                    'renewal_price' => 0,
                    'amount' => 0,
                    'currency' => 'KES',
                ],
            );
        }
    }

    protected function enableSplitShopStoreStock(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_retail_pricing' => true,
            'retail_shop_wholesale_store_stock' => true,
            'allow_sell_from_shop' => true,
            'allow_sell_from_store' => true,
        ]);
        $org->update(['module_settings' => $settings]);
    }

    protected function setMobileProductListMode(string $mode): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'mobile_product_list_mode' => $mode,
        ]);
        $org->update(['module_settings' => $settings]);
    }

    protected function makeMobileUser(): User
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        return User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $admin->role_id,
            'username' => 'mobile_stock_'.uniqid(),
            'email' => null,
            'password' => Hash::make('password'),
            'full_name' => 'Mobile Rep',
            'is_admin' => false,
            'access_scope' => 'branch',
            'login_channels' => ['mobile'],
            'is_active' => true,
        ]);
    }

    protected function loginMobile(User $user): string
    {
        $token = $this->postJson('/api/v1/auth/login', [
            'company_code' => 'DEMO',
            'username' => $user->username,
            'password' => 'password',
            'client_id' => 'MOBILE_STOCK_'.uniqid(),
            'login_channel' => 'mobile',
        ])->assertOk()->json('token');
        $user->forceFill(['must_change_pin' => false])->save();

        return $token;
    }

    public function test_mobile_product_list_excludes_out_of_stock_products(): void
    {
        $user = $this->makeMobileUser();
        $token = $this->loginMobile($user);
        $inStock = Product::firstOrFail();
        $outOfStock = Product::query()
            ->where('product_code', '!=', $inStock->product_code)
            ->firstOrFail();

        CurrentStock::query()
            ->where('product_code', $inStock->product_code)
            ->where('branch_id', $user->branch_id)
            ->update(['shop_quantity' => 5, 'store_quantity' => 10]);

        CurrentStock::query()
            ->where('product_code', $outOfStock->product_code)
            ->where('branch_id', $user->branch_id)
            ->update(['shop_quantity' => 0, 'store_quantity' => 0]);

        $codes = collect(
            $this->withToken($token)
                ->getJson('/api/v1/products', ['per_page' => 200, 'branch_id' => $user->branch_id])
                ->assertOk()
                ->json('data') ?? [],
        )->pluck('product_code')->all();

        $this->assertContains($inStock->product_code, $codes);
        $this->assertNotContains($outOfStock->product_code, $codes);
    }

    public function test_mobile_product_list_uses_has_more_pagination_without_counting_catalogue(): void
    {
        $this->setMobileProductListMode('all_products');
        $user = $this->makeMobileUser();
        $token = $this->loginMobile($user);
        $productCountQueries = 0;

        DB::listen(function (QueryExecuted $query) use (&$productCountQueries): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'count(*)') && str_contains($sql, 'products')) {
                $productCountQueries++;
            }
        });

        $response = $this->withToken($token)
            ->getJson('/api/v1/products?per_page=1')
            ->assertOk()
            ->assertJsonStructure([
                'data',
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ])
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 1);

        $this->assertCount(1, $response->json('data'));
        $this->assertSame(0, $productCountQueries);
    }

    public function test_mobile_product_list_includes_subcategory_name(): void
    {
        $this->setMobileProductListMode('all_products');
        $user = $this->makeMobileUser();
        $token = $this->loginMobile($user);
        $product = Product::query()->whereNotNull('subcategory_id')->firstOrFail();
        $subcategoryName = $product->subCategory?->subcategory_name;

        $this->assertNotEmpty($subcategoryName);

        $row = collect(
            $this->withToken($token)
                ->getJson('/api/v1/products?q='.urlencode($product->product_code).'&per_page=5')
                ->assertOk()
                ->json('data'),
        )->firstWhere('product_code', $product->product_code);

        $this->assertNotNull($row);
        $this->assertSame($subcategoryName, $row['subcategory_name'] ?? null);
        $this->assertSame(
            $user->branch()->value('branch_name'),
            $row['branch_name'] ?? null,
        );

        $codeSuffix = substr((string) $product->product_code, -4);
        $suffixRows = $this->withToken($token)
            ->getJson('/api/v1/products?q='.urlencode($codeSuffix).'&per_page=200')
            ->assertOk()
            ->json('data');
        $this->assertContains(
            $product->product_code,
            collect($suffixRows)->pluck('product_code')->all(),
        );
    }

    public function test_parent_category_filter_combines_with_search_and_pagination_without_changing_subcategory_filter(): void
    {
        $this->setMobileProductListMode('all_products');
        $user = $this->makeMobileUser();
        $token = $this->loginMobile($user);
        $user->forceFill(['must_change_pin' => false])->save();
        $categories = collect(['Category A', 'Category B'])->map(fn ($name) => Category::create([
            'category_name' => $name,
            'organization_id' => $user->organization_id,
            'created_by' => $user->id,
        ]));
        $subcategories = $categories->map(fn ($category) => SubCategory::create([
            'category_id' => $category->id,
            'subcategory_name' => 'Filter Test '.$category->id,
            'organization_id' => $user->organization_id,
            'created_by' => $user->id,
        ]));
        $products = Product::query()->where('organization_id', $user->organization_id)->limit(2)->get();
        $this->assertCount(2, $products);
        $additional = $products[0]->replicate(['id', 'product_code']);
        $additional->product_code = 'CATEGORY-TEST-ADDITIONAL';
        $additional->save();
        $products->push($additional);
        foreach ($products as $index => $product) {
            $product->update([
                'subcategory_id' => $subcategories[$index < 2 ? 0 : 1]->id,
                'product_name' => 'UniqueCategorySearch '.$index,
            ]);
        }
        $params = 'q=UniqueCategorySearch&include_out_of_stock=1&fields=lean&per_page=1&parent_category_id='.$categories[0]->id;
        $response = $this->withToken($token)->getJson('/api/v1/products?'.$params.'&page=1');
        $this->assertSame(200, $response->status(), $response->getContent());
        $first = $response->json();
        $second = $this->withToken($token)->getJson('/api/v1/products?'.$params.'&page=2')->assertOk()->json();
        $this->assertSame(2, $first['meta']['last_page']);
        $this->assertEqualsCanonicalizing(
            [$products[0]->product_code, $products[1]->product_code],
            [$first['data'][0]['product_code'], $second['data'][0]['product_code']],
        );
        $this->assertEquals($categories[0]->id, $first['data'][0]['sub_category']['category_id']);

        $legacy = $this->withToken($token)->getJson(
            '/api/v1/products?q=UniqueCategorySearch&include_out_of_stock=1&filter[category_id]='.$subcategories[1]->id,
        )->assertOk()->json('data');
        $this->assertEquals([$products[2]->product_code], collect($legacy)->pluck('product_code')->all());
        $this->withToken($token)->getJson('/api/v1/products?parent_category_id=invalid')->assertUnprocessable();
    }

    public function test_mobile_product_list_includes_out_of_stock_when_configured(): void
    {
        $this->setMobileProductListMode('all_products');
        $user = $this->makeMobileUser();
        $token = $this->loginMobile($user);
        $inStock = Product::firstOrFail();
        $outOfStock = Product::query()
            ->where('product_code', '!=', $inStock->product_code)
            ->firstOrFail();

        CurrentStock::query()
            ->where('product_code', $inStock->product_code)
            ->where('branch_id', $user->branch_id)
            ->update(['shop_quantity' => 5, 'store_quantity' => 10]);

        CurrentStock::query()
            ->where('product_code', $outOfStock->product_code)
            ->where('branch_id', $user->branch_id)
            ->update(['shop_quantity' => 0, 'store_quantity' => 0]);

        $codes = collect(
            $this->withToken($token)
                ->getJson('/api/v1/products', ['per_page' => 200, 'branch_id' => $user->branch_id])
                ->assertOk()
                ->json('data') ?? [],
        )->pluck('product_code')->all();

        $this->assertContains($inStock->product_code, $codes);
        $this->assertContains($outOfStock->product_code, $codes);
    }

    public function test_mobile_product_list_preserves_split_shop_and_store_stock(): void
    {
        $this->enableSplitShopStoreStock();
        $user = $this->makeMobileUser();
        $token = $this->loginMobile($user);
        $product = Product::firstOrFail();

        CurrentStock::query()
            ->where('product_code', $product->product_code)
            ->where('branch_id', $user->branch_id)
            ->update(['shop_quantity' => 12, 'store_quantity' => 71]);

        $payload = $this->withToken($token)
            ->getJson('/api/v1/products', [
                'q' => $product->product_code,
                'per_page' => 5,
                'branch_id' => $user->branch_id,
            ])
            ->assertOk()
            ->json();

        $row = collect($payload['data'] ?? [])
            ->firstWhere('product_code', $product->product_code);

        $this->assertNotNull($row);
        $this->assertTrue($row['sales_stock_split'] ?? false);
        $this->assertEquals(12.0, (float) $row['stock_in_shop']);
        $this->assertEquals(71.0, (float) $row['stock_in_store']);
        $this->assertEquals(12.0, (float) $row['stock_available_shop']);
        $this->assertEquals(71.0, (float) $row['stock_available_store']);
    }

    public function test_mobile_product_list_includes_wholesale_retail_product_with_store_only_stock(): void
    {
        $this->enableSplitShopStoreStock();
        $user = $this->makeMobileUser();
        $token = $this->loginMobile($user);

        $product = Product::query()->firstOrFail();
        $product->update(['sell_on_retail' => true]);

        CurrentStock::query()
            ->where('product_code', $product->product_code)
            ->where('branch_id', $user->branch_id)
            ->update(['shop_quantity' => 0, 'store_quantity' => 106]);

        $codes = collect(
            $this->withToken($token)
                ->getJson('/api/v1/products', [
                    'q' => $product->product_code,
                    'per_page' => 5,
                    'branch_id' => $user->branch_id,
                ])
                ->assertOk()
                ->json('data') ?? [],
        )->pluck('product_code')->all();

        $this->assertContains($product->product_code, $codes);
    }
}
