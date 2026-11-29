<?php

namespace App\Jobs;

use App\Models\BackgroundTask;
use App\Models\StockTakeSession;
use App\Http\Controllers\Api\V1\Operations\StockTakeOperationsController;
use App\Services\Background\BackgroundTaskService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class SaveStockTakeCountsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public function __construct(
        public string $taskId,
    ) {}

    public function handle(
        BackgroundTaskService $tasks,
        StockTakeOperationsController $operations,
    ): void
    {
        $task = BackgroundTask::query()->find($this->taskId);
        if ($task === null || ! $tasks->markRunning($task)) {
            return;
        }

        try {
            $sessionId = (int) ($task->payload['session_id'] ?? 0);
            $lines = $task->payload['lines'] ?? [];
            if ($sessionId <= 0 || ! is_array($lines) || count($lines) === 0) {
                throw new InvalidArgumentException('Stock take save payload is invalid.');
            }

            $session = StockTakeSession::query()->findOrFail($sessionId);
            if ($session->status === 'completed') {
                throw new InvalidArgumentException('Session already completed.');
            }

            $tasks->updateProgress($task, 10);
            $result = $operations->saveCountsSync($session, $lines);
            $tasks->updateProgress($task, 95);
            $tasks->markCompleted($task, $result);
        } catch (\Throwable $e) {
            Log::warning('SaveStockTakeCountsJob failed', [
                'task_id' => $this->taskId,
                'error' => $e->getMessage(),
            ]);
            $tasks->markFailed($task, $e->getMessage());
            throw $e;
        }
    }
}
