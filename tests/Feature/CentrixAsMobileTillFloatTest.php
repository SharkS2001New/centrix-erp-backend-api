<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureOrganizationLicenseActive;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Till;
use App\Models\User;
use App\Services\Erp\ModuleRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class CentrixAsMobileTillFloatTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function configureAsMobileWithoutExternalPos(User $user, bool $requireFloat): void
    {
        $organization = Organization::findOrFail($user->organization_id);
        $organization->enabled_modules = ModuleRegistry::cascade([
            'sales' => true,
            'sales.pos' => false,
            'sales.backend' => true,
            'inventory' => true,
            'customers_suppliers' => true,
        ]);
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_centrix_as_mobile' => true,
            'require_pos_till_float' => false,
            'require_as_mobile_till_float' => $requireFloat,
        ]);
        $organization->module_settings = $settings;
        $organization->save();
    }

    protected function asMobileToken(User $user): string
    {
        $issued = $user->createToken('AS_MOBILE_TILL_FLOAT_TEST', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $user->organization_id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();

        return $issued->plainTextToken;
    }

    public function test_as_mobile_can_checkout_without_external_pos_subscription(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);
        $user = User::where('username', 'admin')->firstOrFail();
        $this->configureAsMobileWithoutExternalPos($user, false);
        $token = $this->asMobileToken($user);
        $product = Product::firstOrFail();

        $cart = $this->withToken($token)->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'order_source' => 'pos',
            'branch_id' => $user->branch_id,
        ])->assertCreated()->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
        ])->assertCreated();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
            'sales_workspace' => 'centrix_as_mobile',
        ])->assertCreated();
    }

    public function test_as_mobile_float_setting_enables_till_operations_without_external_pos(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $this->configureAsMobileWithoutExternalPos($user, true);
        $permissionId = Permission::query()->where('permission_code', 'pos.till')->value('id');
        DB::table('user_permission_overrides')->insertOrIgnore([
            'user_id' => $user->id,
            'permission_id' => $permissionId,
            'effect' => 'grant',
        ]);
        Cache::forget('user_permission_overrides:'.$user->id.':grant');
        $token = $this->asMobileToken($user);
        $till = Till::firstOrFail();

        $this->withToken($token)->postJson('/api/v1/pos/sessions/open', [
            'till_id' => $till->id,
            'branch_id' => $user->branch_id,
            'working_amount' => 500,
            'payment_type' => 'CASH',
        ])->assertSuccessful();
    }
}
