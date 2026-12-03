<?php

namespace Tests\Feature;

use App\Jobs\GenerateReportExportJob;
use App\Models\BackgroundTask;
use App\Models\Branch;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Models\UserMembership;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class BackgroundTaskRecoveryTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_stale_running_task_is_recovered_before_new_export(): void
    {
        Queue::fake();

        $admin = User::where('username', 'admin')->firstOrFail();

        BackgroundTask::query()->create([
            'id' => (string) Str::uuid(),
            'organization_id' => (int) $admin->organization_id,
            'user_id' => $admin->id,
            'type' => 'report_export',
            'status' => 'running',
            'progress' => 42,
            'payload' => ['source' => 'product_catalog'],
            'started_at' => now()->subMinutes(60),
        ]);

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/background-tasks/report-export', [
            'format' => 'csv',
            'source' => 'product_catalog',
            'filename' => 'products-test',
            'columns' => [
                ['key' => 'product_code', 'label' => 'Code'],
            ],
            'search_params' => ['page' => 1, 'per_page' => 25],
        ])->assertAccepted();

        $this->assertSame(
            1,
            BackgroundTask::query()
                ->where('user_id', $admin->id)
                ->where('status', 'failed')
                ->count(),
        );
    }

    public function test_active_running_task_still_blocks_new_export(): void
    {
        Queue::fake();

        $admin = User::where('username', 'admin')->firstOrFail();

        BackgroundTask::query()->create([
            'id' => (string) Str::uuid(),
            'organization_id' => (int) $admin->organization_id,
            'user_id' => $admin->id,
            'type' => 'report_export',
            'status' => 'running',
            'progress' => 42,
            'payload' => ['source' => 'product_catalog'],
            'started_at' => now()->subMinutes(2),
        ]);

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/background-tasks/report-export', [
            'format' => 'csv',
            'source' => 'product_catalog',
            'filename' => 'products-test',
            'columns' => [
                ['key' => 'product_code', 'label' => 'Code'],
            ],
            'search_params' => ['page' => 1, 'per_page' => 25],
        ])->assertStatus(409);
    }

    public function test_queued_export_keeps_the_global_branch_filter(): void
    {
        Queue::fake();

        $admin = User::where('username', 'admin')->firstOrFail();
        $branch = Branch::query()->create([
            'organization_id' => (int) $admin->organization_id,
            'branch_code' => 'EXPORT-'.Str::upper(Str::random(6)),
            'branch_name' => 'Export branch',
            'is_active' => true,
        ]);
        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v1/background-tasks/report-export?branch_id='.$branch->id, [
            'format' => 'csv',
            'source' => 'product_catalog',
            'columns' => [
                ['key' => 'product_code', 'label' => 'Code'],
            ],
        ])->assertAccepted();

        $task = BackgroundTask::query()->findOrFail($response->json('task_id'));
        $this->assertSame($branch->id, $task->payload['search_params']['branch_id']);
    }

    public function test_product_catalog_export_includes_only_active_products(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $exportPrefix = 'EXPORT-'.Str::upper(Str::random(8));
        $productCode = $exportPrefix.'-ACTIVE';
        $deletedProductCode = $exportPrefix.'-DELETED';
        Product::query()->create([
            'product_code' => $productCode,
            'product_name' => 'Export verification product',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'vat_id' => 1,
            'organization_id' => (int) $admin->organization_id,
            'branch_id' => null,
        ]);
        $deletedProduct = Product::query()->create([
            'product_code' => $deletedProductCode,
            'product_name' => 'Deleted export verification product',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'vat_id' => 1,
            'organization_id' => (int) $admin->organization_id,
            'branch_id' => null,
        ]);
        $deletedProduct->delete();

        $task = BackgroundTask::createPending(
            'report_export',
            (int) $admin->organization_id,
            (int) $admin->id,
            [
                'format' => 'csv',
                'filename' => 'products-test',
                'source' => 'product_catalog',
                'search_params' => [
                    'q' => $exportPrefix,
                    'status' => 'all',
                    'page' => 1,
                    'per_page' => 25,
                ],
                'columns' => [
                    ['key' => 'product_code', 'label' => 'Code'],
                    ['key' => 'product_name', 'label' => 'Name'],
                ],
                'meta' => [],
            ],
        );

        $job = new GenerateReportExportJob($task->id);
        app()->call([$job, 'handle']);

        $task->refresh();

        $this->assertSame('completed', $task->status);
        $this->assertNotEmpty($task->result['disk_path'] ?? null);
        $this->assertSame(1, $task->result['row_count'] ?? null);
        $csvPath = storage_path('app/'.$task->result['disk_path']);
        $this->assertFileExists($csvPath);
        $csv = file_get_contents($csvPath);
        $this->assertStringContainsString($productCode, $csv);
        $this->assertStringNotContainsString($deletedProductCode, $csv);
    }

    public function test_export_uses_the_tasks_linked_organization_membership(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $primaryOrganization = Organization::query()->findOrFail($admin->organization_id);
        $organization = Organization::query()->create([
            'company_code' => 'EXP'.Str::upper(Str::random(5)),
            'org_name' => 'Export Membership Tenant',
            'org_email' => 'export-'.Str::lower(Str::random(8)).'@test.com',
            'primary_tel' => '0700000099',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => $primaryOrganization->enabled_modules,
            'module_settings' => $primaryOrganization->module_settings,
        ]);
        UserMembership::query()->create([
            'user_id' => $admin->id,
            'organization_id' => $organization->id,
            'branch_id' => null,
            'role_id' => $admin->role_id,
            'username' => 'export_'.Str::lower(Str::random(8)),
            'access_scope' => 'org',
            'is_admin' => true,
            'is_active' => true,
        ]);
        $productCode = 'MEM-EXPORT-'.Str::upper(Str::random(6));
        Product::query()->create([
            'product_code' => $productCode,
            'product_name' => 'Membership export product',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'vat_id' => 1,
            'organization_id' => (int) $organization->id,
            'branch_id' => null,
        ]);

        $task = BackgroundTask::createPending(
            'report_export',
            (int) $organization->id,
            (int) $admin->id,
            [
                'format' => 'csv',
                'filename' => 'membership-products',
                'source' => 'api',
                'path' => '/products',
                'search_params' => ['q' => $productCode, 'page' => 1, 'per_page' => 25],
                'columns' => [
                    ['key' => 'product_code', 'label' => 'Code'],
                    ['key' => 'product_name', 'label' => 'Name'],
                ],
                'meta' => [],
            ],
        );

        $job = new GenerateReportExportJob($task->id);
        app()->call([$job, 'handle']);

        $task->refresh();

        $this->assertSame('completed', $task->status);
        $this->assertSame(1, $task->result['row_count'] ?? null);
        $csvPath = storage_path('app/'.$task->result['disk_path']);
        $this->assertFileExists($csvPath);
        $this->assertStringContainsString(
            $productCode,
            file_get_contents($csvPath),
        );
    }
}
