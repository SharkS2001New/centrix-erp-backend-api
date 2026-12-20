<?php

namespace App\Services\Notifications\Handlers;

use App\Models\ActionRequest;
use App\Models\ServiceLaborerPayout;
use App\Models\User;
use App\Services\Accounting\ExpenseApprovalService;
use App\Services\Notifications\Contracts\ActionRequestHandler;

class ExpenseActionRequestHandler implements ActionRequestHandler
{
    public function __construct(protected ExpenseApprovalService $expenses) {}

    public function type(): string
    {
        return 'expense_action';
    }

    public function canApprove(User $user, ActionRequest $request): bool
    {
        return $this->expenses->canApprove($user);
    }

    public function approve(ActionRequest $request, User $user): void
    {
        $expense = $this->expenses->apply($request, $user);
        if ($expense !== null) {
            ServiceLaborerPayout::query()
                ->where('action_request_id', $request->id)
                ->where('status', 'pending')
                ->update([
                    'expense_id' => $expense->id,
                    'status' => 'paid',
                    'updated_at' => now(),
                ]);
        }
    }

    public function reject(ActionRequest $request, User $user, ?string $reason, array $options = []): void
    {
        ServiceLaborerPayout::query()
            ->where('action_request_id', $request->id)
            ->where('status', 'pending')
            ->update([
                'status' => 'rejected',
                'updated_at' => now(),
            ]);
    }
}
