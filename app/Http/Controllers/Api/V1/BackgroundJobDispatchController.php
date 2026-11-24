<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateReportExportJob;
use App\Jobs\ReportBuilderPreviewJob;
use App\Jobs\ReportRunJob;
use App\Services\Background\BackgroundTaskBranchContext;
use App\Services\Background\BackgroundTaskService;
use App\Services\Background\InternalApiPaginator;
use App\Services\Background\ReportExportSearchParams;
use Illuminate\Http\Request;

class BackgroundJobDispatchController extends Controller
{
    public function __construct(
        protected BackgroundTaskService $tasks,
        protected InternalApiPaginator $paginator,
        protected BackgroundTaskBranchContext $branchContext,
    ) {}

    /** POST /background-tasks/report-export */
    public function storeReportExport(Request $request)
    {
        $data = $request->validate([
            'format' => ['required', 'string', 'in:csv,pdf,print'],
            'filename' => ['sometimes', 'string', 'max:120'],
            'source' => ['sometimes', 'string', 'in:api,inline_rows,product_catalog,customer_catalog,supplier_catalog'],
            'path' => ['nullable', 'string', 'max:200'],
            'search_params' => ['sometimes', 'array'],
            'estimated_row_count' => ['sometimes', 'integer', 'min:0'],
            'columns' => ['required', 'array', 'min:1'],
            'columns.*.key' => ['required', 'string', 'max:120'],
            'columns.*.label' => ['required', 'string', 'max:200'],
            'columns.*.align' => ['nullable', 'string', 'max:20'],
            'meta' => ['sometimes', 'array'],
            'footer_row' => ['nullable', 'array'],
            'rows' => ['sometimes', 'array'],
        ]);

        $inlineMax = (int) config('background.inline_rows_max', 5000);
        $pdfMax = (int) config('background.pdf_max_rows', 2500);
        $format = strtolower((string) $data['format']);
        $estimated = (int) ($data['estimated_row_count'] ?? 0);

        if (in_array($format, ['pdf', 'print'], true) && $estimated > $pdfMax) {
            abort(422, "PDF export supports up to {$pdfMax} rows. Use CSV for larger reports.");
        }

        if (isset($data['rows']) && count($data['rows']) > $inlineMax) {
            abort(422, "Inline export supports up to {$inlineMax} rows. Use a server-side export source.");
        }

        $source = $data['source'] ?? 'api';
        if (isset($data['search_params']) && is_array($data['search_params'])) {
            $data['search_params'] = ReportExportSearchParams::sanitize($data['search_params']);
        }
        $data['search_params'] = $this->branchContext->apply($data['search_params'] ?? [], $request);
        if ($source === 'api') {
            $path = (string) ($data['path'] ?? '');
            abort_if($path === '', 422, 'API path is required for report export.');
            $this->paginator->assertAllowedPath($path);
        } elseif ($source === 'inline_rows') {
            abort_if(empty($data['rows']), 422, 'Rows are required for inline export.');
        }

        $user = $request->user();
        $this->tasks->assertNoBlockingTask($user);

        $task = $this->tasks->create('report_export', $user, $data);
        $this->tasks->dispatch(GenerateReportExportJob::class, $task);

        return response()->json([
            'message' => 'Report export queued.',
            'task_id' => $task->id,
        ], 202);
    }

    /** POST /background-tasks/report-run */
    public function storeReportRun(Request $request)
    {
        $data = $request->validate([
            'path' => ['required', 'string', 'max:200'],
            'search_params' => ['sometimes', 'array'],
        ]);

        $this->paginator->assertAllowedPath($data['path']);
        if (isset($data['search_params']) && is_array($data['search_params'])) {
            $data['search_params'] = ReportExportSearchParams::sanitize($data['search_params']);
        }
        $searchParams = $this->branchContext->apply($data['search_params'] ?? [], $request);

        $this->tasks->assertNoBlockingTask($request->user());

        $task = $this->tasks->create('report_run', $request->user(), [
            'path' => $data['path'],
            'search_params' => $searchParams,
        ]);

        $this->tasks->dispatch(ReportRunJob::class, $task);

        return response()->json([
            'message' => 'Report load queued.',
            'task_id' => $task->id,
        ], 202);
    }

    /** POST /background-tasks/report-builder-preview */
    public function storeReportBuilderPreview(Request $request)
    {
        $data = $request->validate([
            'spec' => ['required', 'array'],
            'filters' => ['sometimes', 'array'],
            'workspace_id' => ['nullable', 'string', 'max:50'],
        ]);

        $this->tasks->assertNoBlockingTask($request->user());
        $filters = $this->branchContext->apply($data['filters'] ?? [], $request);

        $task = $this->tasks->create('report_builder_preview', $request->user(), [
            'spec' => $data['spec'],
            'filters' => $filters,
            'workspace_id' => $data['workspace_id'] ?? null,
        ]);

        $this->tasks->dispatch(ReportBuilderPreviewJob::class, $task);

        return response()->json([
            'message' => 'Report preview queued.',
            'task_id' => $task->id,
        ], 202);
    }
}
