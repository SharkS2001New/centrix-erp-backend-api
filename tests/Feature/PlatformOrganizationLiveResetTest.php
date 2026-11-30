<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class PlatformOrganizationLiveResetTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_super_admin_can_mark_an_organization_live_and_live_orgs_cannot_generate_demo_data(): void
    {
        Sanctum::actingAs(User::where('username', 'superadmin')->firstOrFail());
        $organization = Organization::where('company_code', 'DEMO')->firstOrFail();

        $this->patchJson("/api/v1/admin/organizations/{$organization->id}", [
            'is_live' => true,
        ])->assertOk()
            ->assertJsonPath('organization.is_live', true);

        $this->postJson("/api/v1/admin/organizations/{$organization->id}/demo-data")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['demo']);

        $hotel = Organization::query()->create([
            'company_code' => 'LIVEHOTEL',
            'org_name' => 'Live Hotel',
            'org_email' => 'live-hotel@example.test',
            'primary_tel' => '0700000000',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'hotel_bar',
            'is_live' => true,
        ]);
        $this->postJson("/api/v1/admin/organizations/{$hotel->id}/hospitality/seed-demo-data")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['demo']);

        $this->assertDatabaseHas('organizations', [
            'id' => $organization->id,
            'is_live' => true,
        ]);
    }

    public function test_reset_requires_live_confirmation_and_preserves_organization_setup_and_access(): void
    {
        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $organization = Organization::query()->create([
            'company_code' => 'RESETME',
            'org_name' => 'Reset Me Organization',
            'org_email' => 'reset-me@example.test',
            'primary_tel' => '0700000000',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
            'is_live' => true,
        ]);
        $branch = Branch::query()->create([
            'organization_id' => $organization->id,
            'branch_code' => 'HQ',
            'branch_name' => 'Head office',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $user = User::query()->create([
            'organization_id' => $organization->id,
            'branch_id' => $branch->id,
            'role_id' => $superAdmin->role_id,
            'username' => 'reset_user',
            'password' => Hash::make('password'),
            'full_name' => 'Reset User',
            'is_admin' => true,
            'access_scope' => 'org',
            'is_active' => true,
        ]);
        $category = Category::query()->create([
            'category_name' => 'Temporary category',
            'organization_id' => $organization->id,
            'created_by' => $user->id,
        ]);
        DB::table('system_settings')->insert([
            'organization_id' => $organization->id,
        ]);
        DB::table('platform_subscriptions')->insert([
            'organization_id' => $organization->id,
        ]);

        $this->postJson("/api/v1/admin/organizations/{$organization->id}/reset", [
            'confirmation' => $organization->org_name,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm_live']);

        $response = $this->postJson("/api/v1/admin/organizations/{$organization->id}/reset", [
            'confirmation' => $organization->org_name,
            'confirm_live' => true,
        ])->assertOk();
        $this->assertGreaterThan(0, $response->json('deleted_records'));

        $this->assertDatabaseHas('organizations', [
            'id' => $organization->id,
            'is_live' => true,
        ]);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'organization_id' => $organization->id]);
        $this->assertDatabaseHas('branches', ['id' => $branch->id, 'organization_id' => $organization->id]);
        $this->assertDatabaseHas('roles', ['id' => $user->role_id]);
        $this->assertDatabaseMissing('categories', ['id' => $category->id]);
        $this->assertDatabaseHas('system_settings', ['organization_id' => $organization->id]);
        $this->assertDatabaseHas('platform_subscriptions', ['organization_id' => $organization->id]);
    }
}
