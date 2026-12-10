<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PlatformSubscription;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ClassicPosThemeColorsSettingsTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function seedLicense(User $user): void
    {
        PlatformSubscription::query()->firstOrCreate(
            ['organization_id' => $user->organization_id],
            [
                'status' => 'active',
                'seat_count' => 5,
                'current_period_start' => now()->toDateString(),
                'current_period_end' => now()->addYear()->toDateString(),
                'is_trial' => false,
            ],
        );
    }

    public function test_org_admin_can_save_and_clear_classic_pos_theme_colors(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        $this->seedLicense($orgAdmin);
        Sanctum::actingAs($orgAdmin);

        $this->patchJson('/api/v1/erp/settings/sales', [
            'classic_pos_theme_template' => 'rose',
            'classic_pos_theme_colors' => [
                'header' => '#BE185D',
                'button' => '#112233',
                'workspace' => '#CDB48B',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('sales.classic_pos_theme_template', 'rose')
            ->assertJsonPath('sales.classic_pos_theme_colors.header', '#be185d')
            ->assertJsonPath('sales.classic_pos_theme_colors.button', '#112233')
            ->assertJsonPath('sales.classic_pos_theme_colors.workspace', '#cdb48b');

        $org = Organization::findOrFail($orgAdmin->organization_id)->fresh();
        $stored = $org->module_settings['sales']['classic_pos_theme_colors'] ?? null;
        $this->assertIsArray($stored);
        $this->assertSame('#be185d', $stored['header'] ?? null);
        $this->assertSame('#112233', $stored['button'] ?? null);
        $this->assertSame('#cdb48b', $stored['workspace'] ?? null);

        $this->getJson('/api/v1/erp/settings/sales')
            ->assertOk()
            ->assertJsonPath('sales.classic_pos_theme_colors.header', '#be185d')
            ->assertJsonPath('sales.classic_pos_theme_template', 'rose');

        $this->patchJson('/api/v1/erp/settings/sales', [
            'classic_pos_theme_template' => 'rose',
            'classic_pos_theme_colors' => [
                'header' => '#BE185D',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('sales.classic_pos_theme_colors.header', '#be185d');

        $partial = $this->getJson('/api/v1/erp/settings/sales')->assertOk()->json('sales.classic_pos_theme_colors');
        $this->assertSame(['header' => '#be185d'], $partial);

        $this->patchJson('/api/v1/erp/settings/sales', [
            'classic_pos_theme_template' => 'centrix',
            'classic_pos_theme_colors' => [],
        ])
            ->assertOk()
            ->assertJsonPath('sales.classic_pos_theme_colors', [])
            ->assertJsonPath('sales.classic_pos_theme_template', 'centrix');

        $org = Organization::findOrFail($orgAdmin->organization_id)->fresh();
        $this->assertSame([], $org->module_settings['sales']['classic_pos_theme_colors'] ?? null);
    }

    public function test_hotel_org_without_sales_module_can_save_centrix_erp_theme(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        $this->seedLicense($orgAdmin);

        $org = Organization::findOrFail($orgAdmin->organization_id);
        $modules = $org->enabled_modules ?? [];
        foreach (array_keys($modules) as $key) {
            if (str_starts_with((string) $key, 'sales')) {
                $modules[$key] = false;
            }
        }
        $modules['hospitality'] = true;
        $modules['hospitality.backend'] = true;
        $modules['admin'] = true;
        $org->forceFill([
            'deployment_profile' => 'hotel_bar',
            'enabled_modules' => $modules,
        ])->save();

        Sanctum::actingAs($orgAdmin);

        $this->getJson('/api/v1/erp/settings/sales')
            ->assertOk();

        $this->patchJson('/api/v1/erp/settings/sales', [
            'classic_pos_theme_template' => 'midnight',
            'classic_pos_theme_colors' => [
                'header' => '#0F172A',
                'button' => '#38BDF8',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('sales.classic_pos_theme_template', 'midnight')
            ->assertJsonPath('sales.classic_pos_theme_colors.header', '#0f172a')
            ->assertJsonPath('sales.classic_pos_theme_colors.button', '#38bdf8');

        $caps = $this->getJson('/api/v1/erp/capabilities')->assertOk()->json();
        $this->assertSame(
            'midnight',
            $caps['module_settings']['sales']['classic_pos_theme_template'] ?? null,
        );
    }

    public function test_org_admin_can_set_mobile_theme_for_all_users_and_clear_it(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        $this->seedLicense($orgAdmin);
        $theme = [
            'id' => 'emerald',
            'name' => 'Emerald',
            'description' => 'A shared green theme.',
            'primary' => '#087F6E',
            'secondary' => '#D49A24',
            'canvas' => '#EAF3EF',
            'appBar' => '#104B42',
        ];

        Sanctum::actingAs($orgAdmin);
        $this->patchJson('/api/v1/erp/settings/sales', [
            'centrix_mobile_theme' => $theme,
        ])
            ->assertOk()
            ->assertJsonPath('sales.centrix_mobile_theme.id', 'emerald')
            ->assertJsonPath('sales.centrix_mobile_theme.primary', '#087f6e');

        $member = User::query()->create([
            'organization_id' => $orgAdmin->organization_id,
            'branch_id' => $orgAdmin->branch_id,
            'role_id' => $orgAdmin->role_id,
            'username' => 'theme_member_'.uniqid(),
            'password' => $orgAdmin->password,
            'full_name' => 'Theme Member',
            'access_scope' => 'org',
            'is_admin' => false,
            'is_active' => true,
        ]);
        Sanctum::actingAs($member);

        $this->getJson('/api/v1/erp/capabilities')
            ->assertOk()
            ->assertJsonPath('module_settings.sales.centrix_mobile_theme.id', 'emerald');
        $this->patchJson('/api/v1/erp/settings/sales', [
            'centrix_mobile_theme' => null,
        ])->assertForbidden();

        Sanctum::actingAs($orgAdmin);
        $this->patchJson('/api/v1/erp/settings/sales', [
            'centrix_mobile_theme' => null,
        ])
            ->assertOk()
            ->assertJsonPath('sales.centrix_mobile_theme', null);

        $this->assertNull(
            Organization::findOrFail($orgAdmin->organization_id)
                ->fresh()
                ->module_settings['sales']['centrix_mobile_theme'] ?? null,
        );
    }
}
