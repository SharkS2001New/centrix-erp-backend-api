<?php

namespace Tests\Feature;

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class OrganizationCompanyProfileTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_org_admin_can_load_company_profile(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $response = $this->getJson('/api/v1/erp/organization/profile');

        $response->assertOk()
            ->assertJsonPath('organization.company_code', 'DEMO')
            ->assertJsonPath('organization.org_name', 'Demo Wholesalers Ltd')
            ->assertJsonPath('organization.primary_tel', '0700111222')
            ->assertJsonPath('organization.org_address', 'Industrial Area, Nairobi, KE');
    }

    public function test_org_admin_can_update_company_profile_via_profile_endpoint(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->patchJson('/api/v1/erp/organization/profile', [
            'org_name' => 'Updated Demo Name',
            'org_email' => 'contact@updated-demo.test',
            'billing_email' => 'accounts@updated-demo.test',
            'primary_tel' => '0711222333',
            'org_address' => 'Updated address line',
            'additional_info' => 'Dealers in: Mobile Phones, Accessories, TVs.',
        ])->assertOk()
            ->assertJsonPath('organization.org_name', 'Updated Demo Name')
            ->assertJsonPath('organization.org_email', 'contact@updated-demo.test')
            ->assertJsonPath('organization.billing_email', 'accounts@updated-demo.test')
            ->assertJsonPath('organization.primary_tel', '0711222333')
            ->assertJsonPath('organization.org_address', 'Updated address line')
            ->assertJsonPath('organization.additional_info', 'Dealers in: Mobile Phones, Accessories, TVs.');
    }

    public function test_org_admin_must_submit_valid_profile_emails(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->patchJson('/api/v1/erp/organization/profile', [
            'org_email' => 'not-an-email',
            'billing_email' => 'also-not-an-email',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['org_email', 'billing_email']);
    }

    public function test_org_admin_can_upload_company_logo_via_profile_route(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            true,
        );
        $this->assertNotFalse($png);

        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('logo.png', $png);

        $this->post('/api/v1/erp/organization/logo', ['image' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('organization.has_logo', true);

        $this->get('/api/v1/erp/organization/logo/file', ['Accept' => 'image/*'])
            ->assertOk();
    }
}
