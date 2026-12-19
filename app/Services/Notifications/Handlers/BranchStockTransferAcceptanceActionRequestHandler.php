<?php

namespace App\Services\Notifications\Handlers;

use App\Models\ActionRequest;
use App\Models\User;
use App\Services\Inventory\BranchStockTransferAcceptanceService;
use App\Services\Notifications\Contracts\ActionRequestHandler;

class BranchStockTransferAcceptanceActionRequestHandler implements ActionRequestHandler
{
    public function __construct(
        protected BranchStockTransferAcceptanceService $transfers,
    ) {}

    public function type(): string
    {
        return BranchStockTransferAcceptanceService::ACTION_TYPE;
    }

    public function canApprove(User $user, ActionRequest $request): bool
    {
        return $this->transfers->canApprove($user, $request);
    }

    public function approve(ActionRequest $request, User $user): void
    {
        $this->transfers->accept($request, $user);
    }

    public function reject(ActionRequest $request, User $user, ?string $reason, array $options = []): void
    {
        $this->transfers->reject($request, $user, $reason);
    }
}
