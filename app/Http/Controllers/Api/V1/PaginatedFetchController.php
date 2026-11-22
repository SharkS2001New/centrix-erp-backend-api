<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\PaginatedFetchJob;
use App\Services\Background\BackgroundTaskBranchContext;
use App\Services\Background\BackgroundTaskService;
use App\Services\Background\InternalApiPaginator;
use App\Services\Background\ReportExportSearchParams;
use Illuminate\Http\Request;

class PaginatedFetchController extends Controller
{
    public function __construct(
        protected BackgroundTaskService $tasks,
        protected InternalApiPaginator $paginator,
        protected BackgroundTaskBranchContext $branchContext,
    ) {}

    /** POST /background-tasks/paginated-fetch */
    public function store(Request $request)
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

        $task = $this->tasks->create('paginated_fetch', $request->user(), [
            'path' => $data['path'],
            'search_params' => $searchParams,
        ]);

        $this->tasks->dispatch(PaginatedFetchJob::class, $task);

        return response()->json([
            'message' => 'Data fetch queued.',
            'task_id' => $task->id,
        ], 202);
    }
}
