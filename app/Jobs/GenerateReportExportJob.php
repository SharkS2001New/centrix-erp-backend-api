<?php

namespace App\Jobs;

use App\Jobs\Concerns\RunsBackgroundTaskOnce;
use App\Models\BackgroundTask;
use App\Models\Organization;
use App\Models\User;
use App\Services\Auth\TenantAccountResolver;
use App\Services\Background\BackgroundTaskService;
use App\Services\Background\CustomerCatalogExportFetcher;
use App\Services\Background\CustomerCatalogExportMapper;
use App\Services\Background\InternalApiPaginator;
use App\Services\Background\ListExportMapperResolver;
use App\Services\Background\ProductCatalogExportFetcher;
use App\Services\Background\ProductCatalogExportMapper;
use App\Services\Background\ReportExportSearchParams;
use App\Services\Background\ReportExportService;
use App\Services\Background\SupplierCatalogExportFetcher;
use App\Services\Background\SupplierCatalogExportMapper;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use InvalidArgumentException;

class GenerateReportExportJob implements ShouldQueue
{
    use Queueable;
    use RunsBackgroundTaskOnce;

    public int $timeout;

    public function __construct(
        public string $taskId,
    ) {
        $this->onQueue((string) config('queue.names.exports', 'exports'));
        $this->timeout = max(
            3600,
            (int) config('background.job_timeout_long_seconds', 7200),
        );
    }

    public function handle(
        BackgroundTaskService $tasks,
        TenantAccountResolver $tenantAccounts,
        InternalApiPaginator $paginator,
        ProductCatalogExportFetcher $productCatalog,
        ProductCatalogExportMapper $productCatalogMapper,
        CustomerCatalogExportFetcher $customerCatalog,
        CustomerCatalogExportMapper $customerCatalogMapper,
        SupplierCatalogExportFetcher $supplierCatalog,
        SupplierCatalogExportMapper $supplierCatalogMapper,
        ListExportMapperResolver $listExportMappers,
        ReportExportService $exporter,
    ): void {
        $task = BackgroundTask::query()->find($this->taskId);
        if ($this->shouldSkipBackgroundTask($task) || ! $tasks->markRunning($task)) {
            return;
        }
        $tasks->updateProgress($task, 2, 'Started fetching…');

        try {
            $organization = Organization::query()->find($task->organization_id);
            if ($organization === null) {
                throw new InvalidArgumentException('Organization not found for report export task.');
            }
            $account = $tenantAccounts->resolveForCanonicalUser($organization, (int) $task->user_id);
            if ($account === null) {
                throw new InvalidArgumentException('User does not have access to the report export organization.');
            }
            $user = $account->effectiveUser();

            $payload = is_array($task->payload) ? $task->payload : [];
            $format = (string) ($payload['format'] ?? 'csv');
            $columns = $payload['columns'] ?? [];
            $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
            $footerRow = $payload['footer_row'] ?? null;
            $filename = (string) ($payload['filename'] ?? 'report');
            $source = (string) ($payload['source'] ?? 'api');

            if (! is_array($columns) || count($columns) === 0) {
                throw new InvalidArgumentException('Export columns are required.');
            }

            $truncated = false;
            $onProgress = function (int $progress, string $message, ?int $processed = null, ?int $total = null) use ($tasks, $task): void {
                $this->reportProgress($tasks, $task, $progress, $message, $processed, $total);
            };

            $streamSource = $this->buildStreamSource(
                $payload,
                $source,
                $paginator,
                $productCatalog,
                $productCatalogMapper,
                $customerCatalog,
                $customerCatalogMapper,
                $supplierCatalog,
                $supplierCatalogMapper,
                $listExportMappers,
                $user,
                $account->membership?->id,
                $task,
                $tasks,
                $onProgress,
                $truncated,
            );

            $tasks->assertNotCancelled($task);
            $tasks->updateProgress($task, 88, 'Generating file…');

            $file = $exporter->generateStreaming(
                $format,
                $filename,
                $meta,
                $columns,
                is_array($footerRow) ? $footerRow : null,
                (int) $task->organization_id,
                $task->id,
                $streamSource,
                function (int $progress, string $message, ?int $processed = null, ?int $total = null) use ($tasks, $task): void {
                    $this->reportProgress($tasks, $task, $progress, $message, $processed, $total);
                },
            );

            $tasks->assertNotCancelled($task);
            $tasks->updateProgress($task, 98, 'Almost done…');
            $tasks->markCompleted($task, array_merge($file, [
                'truncated' => $truncated || (bool) ($file['truncated'] ?? false) || (bool) ($file['pdf_truncated'] ?? false),
            ]));
        } catch (\Throwable $e) {
            $this->failBackgroundTask($tasks, $task, $e, 'GenerateReportExportJob');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return callable(callable(list<array<string, mixed>>): void): void
     */
    protected function buildStreamSource(
        array $payload,
        string $source,
        InternalApiPaginator $paginator,
        ProductCatalogExportFetcher $productCatalog,
        ProductCatalogExportMapper $productCatalogMapper,
        CustomerCatalogExportFetcher $customerCatalog,
        CustomerCatalogExportMapper $customerCatalogMapper,
        SupplierCatalogExportFetcher $supplierCatalog,
        SupplierCatalogExportMapper $supplierCatalogMapper,
        ListExportMapperResolver $listExportMappers,
        User $user,
        ?int $userMembershipId,
        BackgroundTask $task,
        BackgroundTaskService $tasks,
        callable $onProgress,
        bool &$truncated,
    ): callable {
        return function (callable $onBatch) use (
            $payload,
            $source,
            $paginator,
            $productCatalog,
            $productCatalogMapper,
            $customerCatalog,
            $customerCatalogMapper,
            $supplierCatalog,
            $supplierCatalogMapper,
            $listExportMappers,
            $user,
            $userMembershipId,
            $task,
            $onProgress,
            &$truncated,
        ): void {
            if ($source === 'inline_rows') {
                $rows = $payload['rows'] ?? [];
                if (is_array($rows) && $rows !== []) {
                    $onBatch(array_values(array_filter($rows, 'is_array')));
                }

                return;
            }

            if ($source === 'product_catalog') {
                $searchParams = ReportExportSearchParams::sanitize($payload['search_params'] ?? []);
                $onProgress(8, 'Fetching products…');
                $result = $productCatalog->eachPage(
                    $searchParams,
                    $user,
                    function (array $batch) use ($onBatch, $productCatalogMapper): void {
                        $onBatch($productCatalogMapper->mapBatch($batch));
                    },
                    null,
                    null,
                    $onProgress,
                    $task,
                    $userMembershipId,
                );
                $truncated = $truncated || $result['truncated'];

                return;
            }

            if ($source === 'customer_catalog') {
                $searchParams = ReportExportSearchParams::sanitize($payload['search_params'] ?? []);
                $onProgress(8, 'Fetching customers…');
                $result = $customerCatalog->eachPage(
                    $searchParams,
                    $user,
                    function (array $batch) use ($onBatch, $customerCatalogMapper): void {
                        $onBatch($customerCatalogMapper->mapBatch($batch));
                    },
                    null,
                    null,
                    $onProgress,
                    $task,
                );
                $truncated = $truncated || $result['truncated'];

                return;
            }

            if ($source === 'supplier_catalog') {
                $searchParams = ReportExportSearchParams::sanitize($payload['search_params'] ?? []);
                $onProgress(8, 'Fetching suppliers…');
                $result = $supplierCatalog->eachPage(
                    $searchParams,
                    $user,
                    function (array $batch) use ($onBatch, $supplierCatalogMapper): void {
                        $onBatch($supplierCatalogMapper->mapBatch($batch));
                    },
                    null,
                    null,
                    $onProgress,
                    $task,
                );
                $truncated = $truncated || $result['truncated'];

                return;
            }

            $path = (string) ($payload['path'] ?? '');
            if ($path === '') {
                throw new InvalidArgumentException('API path is required for report export.');
            }

            $searchParams = ReportExportSearchParams::sanitize($payload['search_params'] ?? []);
            $onProgress(8, 'Fetching report data…');
            $mapper = $listExportMappers->resolve($path);
            $result = $paginator->eachPage(
                $path,
                $searchParams,
                $user,
                function (array $batch) use ($onBatch, $mapper): void {
                    $onBatch($mapper !== null ? $mapper->mapBatch($batch) : $batch);
                },
                null,
                null,
                $onProgress,
                $task,
            );
            $truncated = $truncated || $result['truncated'];

        };
    }
}
