<?php

namespace App\Services\Notifications\Handlers;

use App\Models\ActionRequest;
use App\Models\ServiceLaborerLoan;
use App\Models\ServiceLaborerPayout;
use App\Models\ServiceLaborerWeeklyPayoutGroup;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use App\Services\Accounting\ExpenseApprovalService;
use App\Services\Notifications\Contracts\ActionRequestHandler;
use App\Services\Sales\CasualLoanService;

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
            $weeklyGroup = ServiceLaborerWeeklyPayoutGroup::query()
                ->where('action_request_id', $request->id)
                ->where('status', 'pending')
                ->first();
            if ($weeklyGroup !== null) {
                $weeklyGroup->update([
                    'expense_id' => $expense->id,
                    'status' => 'paid',
                ]);
                ServiceLaborerPayout::query()
                    ->where('weekly_payout_group_id', $weeklyGroup->id)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'paid',
                        'updated_at' => now(),
                    ]);

                return;
            }

            ServiceLaborerPayout::query()
                ->where('action_request_id', $request->id)
                ->where('status', 'pending')
                ->update([
                    'expense_id' => $expense->id,
                    'status' => 'paid',
                    'updated_at' => now(),
                ]);

            if (Schema::hasTable('service_laborer_loans')
                && Schema::hasColumn('service_laborer_loans', 'action_request_id')) {
                ServiceLaborerLoan::query()
                    ->where('action_request_id', $request->id)
                    ->whereNull('expense_id')
                    ->update([
                        'expense_id' => $expense->id,
                        'updated_at' => now(),
                    ]);
            }
        }
    }

    public function reject(ActionRequest $request, User $user, ?string $reason, array $options = []): void
    {
        $weeklyGroup = ServiceLaborerWeeklyPayoutGroup::query()
            ->where('action_request_id', $request->id)
            ->where('status', 'pending')
            ->first();
        if ($weeklyGroup !== null) {
            $payoutIds = ServiceLaborerPayout::query()
                ->where('weekly_payout_group_id', $weeklyGroup->id)
                ->where('status', 'pending')
                ->pluck('id');
            $weeklyGroup->update(['status' => 'rejected']);
            ServiceLaborerPayout::query()
                ->where('weekly_payout_group_id', $weeklyGroup->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'rejected',
                    'updated_at' => now(),
                ]);
            $loans = app(CasualLoanService::class);
            foreach ($payoutIds as $payoutId) {
                $loans->reversePayoutDeduction((int) $payoutId);
            }

            return;
        }

        $payoutIds = ServiceLaborerPayout::query()
            ->where('action_request_id', $request->id)
            ->where('status', 'pending')
            ->pluck('id');
        ServiceLaborerPayout::query()
            ->where('action_request_id', $request->id)
            ->where('status', 'pending')
            ->update([
                'status' => 'rejected',
                'updated_at' => now(),
            ]);
        $loans = app(CasualLoanService::class);
        foreach ($payoutIds as $payoutId) {
            $loans->reversePayoutDeduction((int) $payoutId);
        }

        if (Schema::hasTable('service_laborer_loans')
            && Schema::hasColumn('service_laborer_loans', 'action_request_id')) {
            ServiceLaborerLoan::query()
                ->where('action_request_id', $request->id)
                ->whereNull('expense_id')
                ->where('status', 'open')
                ->update([
                    'status' => 'cancelled',
                    'balance' => 0,
                    'updated_at' => now(),
                ]);
        }
    }
}
