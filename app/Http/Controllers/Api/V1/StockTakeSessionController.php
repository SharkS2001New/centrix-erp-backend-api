<?php
namespace App\Http\Controllers\Api\V1;

use App\Models\StockTakeSession;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class StockTakeSessionController extends BaseResourceController
{
    protected function modelClass(): string { return StockTakeSession::class; }

    public function store(Request $request)
    {
        $this->rejectCompletedCreation($request);

        return parent::store($request);
    }

    public function update(Request $request, string $id)
    {
        $session = $this->findScopedModel($request, $id);
        if (
            $session->status === 'completed'
            && $request->exists('status')
            && ! $this->requestsCompletion($request)
        ) {
            throw ValidationException::withMessages([
                'status' => ['A completed stock take cannot be reopened through the resource endpoint.'],
            ]);
        }

        if ($this->requestsCompletion($request)) {
            return app(\App\Http\Controllers\Api\V1\Operations\StockTakeOperationsController::class)
                ->complete($request, (int) $id);
        }

        return parent::update($request, $id);
    }

    private function rejectCompletedCreation(Request $request): void
    {
        if ($this->requestsCompletion($request)) {
            throw ValidationException::withMessages([
                'status' => ['Create stock-take sessions as in progress, then complete them through the stock-take workflow.'],
            ]);
        }
    }

    private function requestsCompletion(Request $request): bool
    {
        $status = $request->input('status');

        return is_string($status) && strtolower(trim($status)) === 'completed';
    }
}
