<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\User;
use App\Services\Reports\ReportBuilderService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ReportBuilderTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected ReportBuilderService $builder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($this->user);
        $this->builder = app(ReportBuilderService::class);
    }

    /** @return array<string, mixed> */
    protected function reportSources(): array
    {
        return config('report_builder.sources', []);
    }

    protected function allowedSourceCount(?string $workspaceId): int
    {
        return count($this->builder->allowedSourceKeys($workspaceId));
    }

    public function test_builder_schema_is_scoped_to_backoffice_by_default(): void
    {
        $response = $this->getJson('/api/v1/reports/builder/schema')
            ->assertOk()
            ->assertJsonStructure(['workspace_id', 'sources', 'modules', 'aggregates', 'chart_types']);

        $sources = $response->json('sources');
        $this->assertSame('backoffice', $response->json('workspace_id'));
        $this->assertCount($this->allowedSourceCount('backoffice'), $sources);
        $this->assertNull($response->json('max_columns'));
        $this->assertNull($response->json('max_group_by'));

        $modules = collect($sources)->pluck('module')->unique()->values()->all();
        $this->assertContains('Sales', $modules);
        $this->assertContains('Inventory', $modules);
        $this->assertNotContains('HR', $modules);
        $this->assertNotContains('Accounting', $modules);
    }

    public function test_builder_schema_is_scoped_to_workspace(): void
    {
        $hrResponse = $this->getJson('/api/v1/reports/builder/schema?workspace_id=hr')
            ->assertOk();

        $this->assertSame('hr', $hrResponse->json('workspace_id'));
        $this->assertCount($this->allowedSourceCount('hr'), $hrResponse->json('sources'));

        $modules = collect($hrResponse->json('sources'))->pluck('module')->unique()->values()->all();
        $this->assertSame(['HR'], $modules);

        $accountingResponse = $this->getJson('/api/v1/reports/builder/schema?workspace_id=accounting')
            ->assertOk();

        $this->assertSame('accounting', $accountingResponse->json('workspace_id'));
        $accountingModules = collect($accountingResponse->json('sources'))->pluck('module')->unique()->sort()->values()->all();
        $this->assertSame(['Accounting', 'Payments'], $accountingModules);
    }

    public function test_distribution_schema_includes_logistics_sources(): void
    {
        $response = $this->getJson('/api/v1/reports/builder/schema?workspace_id=distribution')
            ->assertOk();

        $this->assertSame('distribution', $response->json('workspace_id'));
        $modules = collect($response->json('sources'))->pluck('module')->unique()->sort()->values()->all();
        $this->assertSame(['Logistics', 'Sales'], $modules);
        $this->assertContains('dispatch_trips', collect($response->json('sources'))->pluck('key')->all());
    }

    public function test_hospitality_schema_excludes_retail_sales(): void
    {
        $response = $this->getJson('/api/v1/reports/builder/schema?workspace_id=hospitality_backoffice')
            ->assertOk();

        $this->assertSame('hospitality_backoffice', $response->json('workspace_id'));
        $modules = collect($response->json('sources'))->pluck('module')->unique()->sort()->values()->all();
        $this->assertSame(['Hospitality', 'Inventory', 'Purchasing'], $modules);
        $this->assertNotContains('Sales', $modules);
        $keys = collect($response->json('sources'))->pluck('key')->all();
        $this->assertContains('hospitality_checks', $keys);
        $this->assertContains('hospitality_folios', $keys);
        $this->assertNotContains('sales', $keys);
    }

    public function test_hospitality_can_preview_checks_source(): void
    {
        $this->postJson('/api/v1/reports/builder/preview', [
            'spec' => [
                'source' => 'hospitality_checks',
                'sources' => ['hospitality_checks'],
                'columns' => [
                    ['source' => 'hospitality_checks', 'field' => 'status', 'label' => 'Status'],
                    ['source' => 'hospitality_checks', 'field' => 'total', 'label' => 'Total', 'aggregate' => 'sum'],
                ],
                'group_by' => ['status'],
            ],
            'per_page' => 10,
            'workspace_id' => 'hospitality_backoffice',
        ])->assertOk()->assertJsonStructure(['data']);
    }

    public function test_branch_scoped_preview_uses_the_assigned_branch(): void
    {
        $assignedBranch = Branch::query()->create([
            'organization_id' => (int) $this->user->organization_id,
            'branch_code' => 'REPORT-'.Str::upper(Str::random(6)),
            'branch_name' => 'Assigned report branch',
            'is_active' => true,
        ]);
        $otherBranch = Branch::query()->create([
            'organization_id' => (int) $this->user->organization_id,
            'branch_code' => 'REPORT-'.Str::upper(Str::random(6)),
            'branch_name' => 'Other report branch',
            'is_active' => true,
        ]);
        $this->user->forceFill([
            'access_scope' => 'branch',
            'branch_id' => $assignedBranch->id,
            'is_admin' => false,
        ])->save();
        Sanctum::actingAs($this->user);

        $spec = [
            'source' => 'sales',
            'columns' => [['field' => 'order_num', 'label' => 'Order']],
        ];
        $builder = \Mockery::mock(ReportBuilderService::class);
        $builder->shouldReceive('validateSpec')->once()->andReturn($spec);
        $builder->shouldReceive('run')
            ->once()
            ->andReturnUsing(function ($user, $actualSpec, $filters) use ($assignedBranch) {
                $this->assertSame((int) $assignedBranch->id, (int) $filters['branch_id']);

                return new LengthAwarePaginator([], 0, 50);
            });
        $this->app->instance(ReportBuilderService::class, $builder);

        $this->postJson('/api/v1/reports/builder/preview?branch_id='.$otherBranch->id, [
            'spec' => $spec,
            'branch_id' => $otherBranch->id,
        ])->assertOk();
    }

    public function test_distribution_can_preview_dispatch_trips(): void
    {
        $this->postJson('/api/v1/reports/builder/preview', [
            'spec' => [
                'source' => 'dispatch_trips',
                'sources' => ['dispatch_trips'],
                'columns' => [
                    ['source' => 'dispatch_trips', 'field' => 'status', 'label' => 'Status'],
                    ['source' => 'dispatch_trips', 'field' => 'trip_count', 'label' => 'Trips', 'aggregate' => 'count'],
                ],
                'group_by' => ['status'],
            ],
            'per_page' => 10,
            'workspace_id' => 'distribution',
        ])->assertOk()->assertJsonStructure(['data']);
    }

    public function test_builder_sources_catalog_is_grouped_by_module(): void
    {
        $response = $this->getJson('/api/v1/reports/builder/sources?workspace_id=backoffice')
            ->assertOk()
            ->assertJsonStructure(['workspace_id', 'modules', 'source_count', 'sources_by_module']);

        $this->assertSame('backoffice', $response->json('workspace_id'));
        $this->assertSame($this->allowedSourceCount('backoffice'), $response->json('source_count'));
        $this->assertArrayHasKey('Sales', $response->json('sources_by_module'));
    }

    public function test_grouped_report_auto_includes_dimension_columns_in_group_by(): void
    {
        $spec = [
            'source' => 'sales',
            'columns' => [
                ['field' => 'channel', 'label' => 'Channel'],
                ['field' => 'branch_name', 'label' => 'Branch'],
                ['field' => 'customer_name', 'label' => 'Customer'],
                ['field' => 'order_total', 'label' => 'Total', 'aggregate' => 'sum', 'alias' => 'total_sales'],
            ],
            'group_by' => ['channel'],
        ];

        $validated = $this->builder->validateSpec($spec, 'backoffice');

        $this->assertEqualsCanonicalizing(
            ['channel', 'branch_name', 'customer_name'],
            $validated['group_by']
        );

        $byField = collect($validated['columns'])->keyBy('field');
        $this->assertNull($byField['channel']['aggregate']);
        $this->assertNull($byField['branch_name']['aggregate']);
        $this->assertNull($byField['customer_name']['aggregate']);
        $this->assertSame('sum', $byField['order_total']['aggregate']);

        $result = $this->builder->run($this->user, $validated, ['per_page' => 5], 'backoffice');
        $this->assertGreaterThanOrEqual(0, $result->total());
    }

    public function test_no_column_limit_on_custom_report(): void
    {
        $columns = [];
        for ($i = 0; $i < 15; $i++) {
            $columns[] = ['field' => 'channel', 'label' => "Channel {$i}", 'alias' => "channel_{$i}"];
        }
        $columns[] = ['field' => 'order_total', 'label' => 'Total', 'aggregate' => 'sum', 'alias' => 'total_sales'];

        $spec = [
            'source' => 'sales',
            'columns' => $columns,
            'group_by' => ['channel', 'sale_day', 'branch_name', 'payment_status', 'order_num'],
        ];

        $this->postJson('/api/v1/reports/builder/preview', [
            'spec' => $spec,
            'per_page' => 5,
            'workspace_id' => 'backoffice',
        ])->assertOk();
    }

    public function test_backoffice_can_preview_operations_sources(): void
    {
        $specs = [
            [
                'source' => 'products',
                'columns' => [
                    ['field' => 'product_name', 'label' => 'Product'],
                    ['field' => 'unit_price', 'label' => 'Price', 'aggregate' => 'avg', 'alias' => 'avg_price'],
                ],
                'group_by' => ['product_name'],
            ],
            [
                'source' => 'lpo_orders',
                'columns' => [
                    ['field' => 'supplier_name', 'label' => 'Supplier'],
                    ['field' => 'total_amount', 'label' => 'Total', 'aggregate' => 'sum', 'alias' => 'total'],
                ],
                'group_by' => ['supplier_name'],
            ],
        ];

        foreach ($specs as $spec) {
            if (! isset($this->reportSources()[$spec['source']])) {
                continue;
            }

            $this->postJson('/api/v1/reports/builder/preview', [
                'spec' => $spec,
                'per_page' => 5,
                'workspace_id' => 'backoffice',
            ])->assertOk()->assertJsonStructure(['data']);
        }
    }

    public function test_hr_source_is_rejected_in_accounting_workspace(): void
    {
        if (! isset($this->reportSources()['employees'])) {
            $this->markTestSkipped('employees source not configured');
        }

        $spec = [
            'source' => 'employees',
            'columns' => [
                ['field' => 'department_name', 'label' => 'Department'],
                ['field' => 'employee_count', 'label' => 'Headcount', 'aggregate' => 'count', 'alias' => 'headcount'],
            ],
            'group_by' => ['department_name'],
        ];

        $this->postJson('/api/v1/reports/builder/preview', [
            'spec' => $spec,
            'per_page' => 5,
            'workspace_id' => 'accounting',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['source']);
    }

    public function test_hr_workspace_can_preview_hr_sources(): void
    {
        if (! isset($this->reportSources()['employees'])) {
            $this->markTestSkipped('employees source not configured');
        }

        $spec = [
            'source' => 'employees',
            'columns' => [
                ['field' => 'department_name', 'label' => 'Department'],
                ['field' => 'employee_count', 'label' => 'Headcount', 'aggregate' => 'count', 'alias' => 'headcount'],
            ],
            'group_by' => ['department_name'],
        ];

        $this->postJson('/api/v1/reports/builder/preview', [
            'spec' => $spec,
            'per_page' => 5,
            'workspace_id' => 'hr',
        ])->assertOk()->assertJsonStructure(['data']);
    }

    public function test_can_save_unlimited_report_templates(): void
    {
        $spec = [
            'source' => 'sales',
            'columns' => [
                ['field' => 'channel', 'label' => 'Channel'],
                ['field' => 'order_total', 'label' => 'Total', 'aggregate' => 'sum', 'alias' => 'total_sales'],
            ],
            'group_by' => ['channel'],
        ];

        for ($i = 1; $i <= 3; $i++) {
            $this->postJson('/api/v1/reports/builder/templates', [
                'name' => "Sales by channel {$i}",
                'description' => 'Test template',
                'spec' => $spec,
                'is_shared' => true,
                'workspace_id' => 'backoffice',
            ])->assertCreated();
        }

        $this->getJson('/api/v1/reports/builder/templates?workspace_id=backoffice')
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function test_builder_schema_includes_blend_dimensions(): void
    {
        $response = $this->getJson('/api/v1/reports/builder/schema?workspace_id=backoffice')
            ->assertOk();

        $this->assertGreaterThan(0, count($response->json('blend_dimensions')));
        $this->assertSame(4, $response->json('max_sources'));
    }

    public function test_can_preview_blended_multi_source_report(): void
    {
        if (! isset($this->reportSources()['sales'], $this->reportSources()['returns'])) {
            $this->markTestSkipped('sales/returns sources not configured');
        }

        $spec = [
            'sources' => ['sales', 'returns'],
            'source' => 'sales',
            'blend_by' => 'month',
            'columns' => [
                [
                    'source' => 'sales',
                    'field' => 'order_total',
                    'label' => 'Sales total',
                    'aggregate' => 'sum',
                    'alias' => 'total_sales',
                ],
                [
                    'source' => 'returns',
                    'field' => 'amount',
                    'label' => 'Returns total',
                    'aggregate' => 'sum',
                    'alias' => 'total_returns',
                ],
            ],
            'group_by' => [],
        ];

        $this->postJson('/api/v1/reports/builder/preview', [
            'spec' => $spec,
            'per_page' => 5,
            'workspace_id' => 'backoffice',
        ])->assertOk()->assertJsonStructure(['data']);
    }

    public function test_can_preview_joined_sales_and_products_report(): void
    {
        if (! isset($this->reportSources()['sales'], $this->reportSources()['products'])) {
            $this->markTestSkipped('sales/products sources not configured');
        }

        $spec = [
            'sources' => ['sales', 'products'],
            'source' => 'sales',
            'columns' => [
                [
                    'source' => 'products',
                    'field' => 'product_name',
                    'label' => 'Product',
                    'alias' => 'product_name',
                ],
                [
                    'source' => 'sales',
                    'field' => 'order_total',
                    'label' => 'Sales total',
                    'aggregate' => 'sum',
                    'alias' => 'total_sales',
                ],
            ],
            'group_by' => [
                ['source' => 'products', 'field' => 'product_name'],
            ],
        ];

        $this->postJson('/api/v1/reports/builder/preview', [
            'spec' => $spec,
            'per_page' => 5,
            'workspace_id' => 'backoffice',
        ])->assertOk()->assertJsonStructure(['data']);
    }

    public function test_can_preview_joined_sales_and_stock_report(): void
    {
        if (! isset($this->reportSources()['sales'], $this->reportSources()['stock'])) {
            $this->markTestSkipped('sales/stock sources not configured');
        }

        $spec = [
            'sources' => ['sales', 'stock'],
            'source' => 'sales',
            'columns' => [
                ['source' => 'sales', 'field' => 'order_num', 'alias' => 'sales_order_num'],
                ['source' => 'stock', 'field' => 'product_name', 'alias' => 'stock_product_name'],
                ['source' => 'stock', 'field' => 'product_code', 'alias' => 'stock_product_code'],
                ['source' => 'stock', 'field' => 'shop_quantity', 'alias' => 'stock_shop_quantity'],
            ],
        ];

        $this->postJson('/api/v1/reports/builder/preview', [
            'spec' => $spec,
            'per_page' => 5,
            'workspace_id' => 'backoffice',
        ])->assertOk()->assertJsonStructure(['data']);
    }

    public function test_joined_report_supports_products_as_primary_source(): void
    {
        if (! isset($this->reportSources()['sales'], $this->reportSources()['products'])) {
            $this->markTestSkipped('sales/products sources not configured');
        }

        $spec = [
            'sources' => ['sales', 'products'],
            'source' => 'products',
            'columns' => [
                ['source' => 'products', 'field' => 'product_name', 'alias' => 'product_name'],
                ['source' => 'sales', 'field' => 'order_total', 'aggregate' => 'sum', 'alias' => 'total_sales'],
            ],
            'group_by' => [
                ['source' => 'products', 'field' => 'product_name'],
            ],
        ];

        $this->postJson('/api/v1/reports/builder/preview', [
            'spec' => $spec,
            'per_page' => 5,
            'workspace_id' => 'backoffice',
        ])->assertOk()->assertJsonStructure(['data']);
    }

    public function test_can_save_preview_and_run_custom_report(): void
    {
        $spec = [
            'source' => 'sales',
            'columns' => [
                ['field' => 'channel', 'label' => 'Channel'],
                ['field' => 'order_total', 'label' => 'Total', 'aggregate' => 'sum', 'alias' => 'total_sales'],
            ],
            'group_by' => ['channel'],
            'sort' => ['field' => 'total_sales', 'direction' => 'desc'],
        ];

        $this->postJson('/api/v1/reports/builder/preview', [
            'spec' => $spec,
            'per_page' => 10,
            'workspace_id' => 'backoffice',
        ])->assertOk()->assertJsonStructure(['data']);

        $create = $this->postJson('/api/v1/reports/builder/templates', [
            'name' => 'Sales by channel (custom)',
            'description' => 'Test template',
            'spec' => $spec,
            'is_shared' => true,
            'workspace_id' => 'backoffice',
        ])->assertCreated();

        $id = $create->json('id');
        $this->assertNotNull($id);

        $this->getJson("/api/v1/reports/builder/templates/{$id}/run?per_page=5&workspace_id=backoffice")
            ->assertOk()
            ->assertJsonStructure(['data']);

        $this->getJson("/api/v1/reports/builder/templates/{$id}?workspace_id=backoffice")
            ->assertOk()
            ->assertJsonPath('definition.title', 'Sales by channel (custom)');

        $this->getJson('/api/v1/reports/builder/templates?workspace_id=backoffice')
            ->assertOk()
            ->assertJsonFragment([
                'name' => 'Sales by channel (custom)',
                'category_id' => 'sales',
                'category_label' => 'Sales Reports',
                'report_module' => 'sales.reports',
                'primary_source' => 'sales',
            ]);
    }

    public function test_suggest_requires_instruction(): void
    {
        $this->postJson('/api/v1/reports/builder/suggest', [
            'workspace_id' => 'backoffice',
        ])->assertStatus(422);
    }

    public function test_suggest_returns_validated_draft_from_ai(): void
    {
        if (! isset($this->reportSources()['sales'])) {
            $this->markTestSkipped('sales source not configured');
        }

        $org = \App\Models\Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['ai'] = array_merge(is_array($settings['ai'] ?? null) ? $settings['ai'] : [], [
            'enabled' => true,
            'provider' => 'openai',
            'api_key' => 'sk-test-report-builder-suggest',
            'model' => 'gpt-4o-mini',
            'base_url' => '',
        ]);
        $org->update(['module_settings' => $settings]);

        \Illuminate\Support\Facades\Http::fake([
            'api.openai.com/*' => \Illuminate\Support\Facades\Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'name' => 'Daily sales totals',
                            'description' => 'Sales by day with order totals',
                            'sources' => ['sales'],
                            'columns' => [
                                ['source' => 'sales', 'field' => 'sale_day'],
                                ['source' => 'sales', 'field' => 'order_total', 'aggregate' => 'sum'],
                                ['source' => 'sales', 'field' => 'payment_status'],
                            ],
                            'group_by' => ['sale_day', 'payment_status'],
                            'blend_by' => null,
                        ]),
                    ],
                ]],
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/reports/builder/suggest', [
            'instruction' => 'Daily sales totals by payment status',
            'workspace_id' => 'backoffice',
        ])->assertOk();

        $response
            ->assertJsonPath('name', 'Daily sales totals')
            ->assertJsonPath('description', 'Sales by day with order totals')
            ->assertJsonPath('spec.source', 'sales')
            ->assertJsonPath('spec.sources.0', 'sales')
            ->assertJsonPath('mode', 'ai')
            ->assertJsonPath('provider', 'openai');

        $columns = collect($response->json('spec.columns'));
        $this->assertTrue($columns->contains(fn ($c) => ($c['field'] ?? null) === 'sale_day'));
        $this->assertTrue($columns->contains(fn ($c) => ($c['field'] ?? null) === 'order_total'));
    }

    public function test_suggest_uses_gemini_when_org_provider_is_gemini(): void
    {
        if (! isset($this->reportSources()['sales'])) {
            $this->markTestSkipped('sales source not configured');
        }

        $org = \App\Models\Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['ai'] = array_merge(is_array($settings['ai'] ?? null) ? $settings['ai'] : [], [
            'enabled' => true,
            'provider' => 'gemini',
            'api_key' => 'test-gemini-key',
            'model' => 'gemini-3.6-flash',
            'base_url' => '',
        ]);
        $org->update(['module_settings' => $settings]);

        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'name' => 'Gemini sales report',
                                'description' => 'Suggested via Gemini',
                                'sources' => ['sales'],
                                'columns' => [
                                    ['source' => 'sales', 'field' => 'sale_day'],
                                    ['source' => 'sales', 'field' => 'order_total', 'aggregate' => 'sum'],
                                ],
                                'group_by' => ['sale_day'],
                                'blend_by' => null,
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/reports/builder/suggest', [
            'instruction' => 'Daily sales totals',
            'workspace_id' => 'backoffice',
        ])->assertOk();

        $response
            ->assertJsonPath('mode', 'ai')
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('name', 'Gemini sales report')
            ->assertJsonPath('spec.sources.0', 'sales');
    }

    public function test_suggest_rejects_unknown_fields_and_keeps_valid_ones(): void
    {
        if (! isset($this->reportSources()['sales'])) {
            $this->markTestSkipped('sales source not configured');
        }

        $org = \App\Models\Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['ai'] = array_merge(is_array($settings['ai'] ?? null) ? $settings['ai'] : [], [
            'enabled' => true,
            'provider' => 'openai',
            'api_key' => 'sk-test-report-builder-suggest',
            'model' => 'gpt-4o-mini',
            'base_url' => '',
        ]);
        $org->update(['module_settings' => $settings]);

        \Illuminate\Support\Facades\Http::fake([
            'api.openai.com/*' => \Illuminate\Support\Facades\Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'name' => 'Sales overview',
                            'description' => null,
                            'sources' => ['sales', 'not_a_real_source'],
                            'columns' => [
                                ['source' => 'sales', 'field' => 'order_total'],
                                ['source' => 'sales', 'field' => 'made_up_field'],
                            ],
                        ]),
                    ],
                ]],
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/reports/builder/suggest', [
            'instruction' => 'Show me sales totals',
            'workspace_id' => 'backoffice',
        ])->assertOk();

        $this->assertSame(['sales'], $response->json('spec.sources'));
        $fields = collect($response->json('spec.columns'))->pluck('field')->all();
        $this->assertContains('order_total', $fields);
        $this->assertNotContains('made_up_field', $fields);
    }

    public function test_suggest_works_without_ai_using_local_keywords(): void
    {
        if (! isset($this->reportSources()['sales'])) {
            $this->markTestSkipped('sales source not configured');
        }

        $org = \App\Models\Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['ai'] = array_merge(is_array($settings['ai'] ?? null) ? $settings['ai'] : [], [
            'enabled' => false,
            'api_key' => '',
        ]);
        $org->update(['module_settings' => $settings]);

        \Illuminate\Support\Facades\Http::fake();

        $response = $this->postJson('/api/v1/reports/builder/suggest', [
            'instruction' => 'Daily sales totals by payment status unpaid',
            'workspace_id' => 'backoffice',
        ])->assertOk();

        $response
            ->assertJsonPath('mode', 'local')
            ->assertJsonPath('spec.sources.0', 'sales');

        $fields = collect($response->json('spec.columns'))->pluck('field')->all();
        $this->assertNotEmpty($fields);
        $this->assertTrue(
            collect($fields)->intersect(['sale_day', 'order_total', 'payment_status', 'amount_paid'])->isNotEmpty()
        );

        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_hr_local_suggest_stays_in_hr_sources(): void
    {
        if (! isset($this->reportSources()['employees'])) {
            $this->markTestSkipped('employees source not configured');
        }

        $org = \App\Models\Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['ai'] = array_merge(is_array($settings['ai'] ?? null) ? $settings['ai'] : [], [
            'enabled' => false,
            'api_key' => '',
        ]);
        $org->update(['module_settings' => $settings]);

        \Illuminate\Support\Facades\Http::fake();

        $response = $this->postJson('/api/v1/reports/builder/suggest', [
            'instruction' => 'Headcount by department',
            'workspace_id' => 'hr',
        ])->assertOk();

        $response->assertJsonPath('mode', 'local');
        $sources = $response->json('spec.sources') ?? [];
        $this->assertNotEmpty($sources);

        $allowed = $this->builder->allowedSourceKeys('hr');
        foreach ($sources as $key) {
            $this->assertContains($key, $allowed, "HR suggest returned non-HR source: {$key}");
        }
        $this->assertNotContains('sales', $sources);
        $this->assertNotContains('sale_items', $sources);

        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_suggest_rejects_more_than_100_words(): void
    {
        $words = implode(' ', array_fill(0, 101, 'sales'));
        $this->postJson('/api/v1/reports/builder/suggest', [
            'instruction' => $words,
            'workspace_id' => 'backoffice',
        ])->assertStatus(422);
    }
}
