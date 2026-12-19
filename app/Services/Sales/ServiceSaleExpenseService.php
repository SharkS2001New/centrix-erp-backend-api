<?php

namespace App\Services\Sales;

use App\Models\Expense;
use App\Models\AccountingExportQueue;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Accounting\AutoJournalHelper;
use App\Services\Accounting\JournalPostingService;
use App\Services\Accounting\ReferenceJournalReversalService;
use App\Services\Erp\CapabilityGate;
use Illuminate\Support\Facades\DB;

class ServiceSaleExpenseService
{
    public function __construct(
        protected AutoJournalHelper $journals,
        protected JournalPostingService $posting,
        protected ReferenceJournalReversalService $reversals,
    ) {}

    public function syncForSale(Sale $sale, User $user, CapabilityGate $gate): void
    {
        $items = SaleItem::query()->where('sale_id', $sale->id)->orderBy('line_no')->get();
        $currentLineNumbers = [];

        foreach ($items as $item) {
            $lineNo = (int) $item->line_no;
            $currentLineNumbers[] = $lineNo;
            $this->syncLine($sale, $item, $user, $gate);
        }

        $staleExpenses = Expense::query()
            ->where('service_sale_id', $sale->id)
            ->whereNotIn('service_line_no', $currentLineNumbers === [] ? [-1] : $currentLineNumbers)
            ->lockForUpdate()
            ->get();

        foreach ($staleExpenses as $expense) {
            $this->removeExpense($expense, $user, $gate);
        }
    }

    public function cancelForSale(Sale $sale, User $user, CapabilityGate $gate): void
    {
        $expenses = Expense::query()
            ->where('service_sale_id', $sale->id)
            ->lockForUpdate()
            ->get();

        foreach ($expenses as $expense) {
            $this->removeExpense($expense, $user, $gate);
        }
    }

    private function syncLine(Sale $sale, SaleItem $item, User $user, CapabilityGate $gate): void
    {
        $expense = Expense::withTrashed()
            ->where('service_sale_id', $sale->id)
            ->where('service_line_no', $item->line_no)
            ->lockForUpdate()
            ->first();

        $entries = is_array($item->service_expenses) ? $item->service_expenses : [];
        $amount = round(array_sum(array_map(
            static fn (array $entry): float => (float) ($entry['amount'] ?? 0),
            $entries,
        )), 2);

        if ($amount <= 0) {
            if ($expense && ! $expense->trashed()) {
                $this->removeExpense($expense, $user, $gate);
            }

            return;
        }

        $details = implode(', ', array_map(
            static fn (array $entry): string => trim((string) ($entry['description'] ?? '')),
            $entries,
        ));
        $description = mb_substr(
            'Service expense: '.trim((string) $item->product_name).' - '.$details,
            0,
            200,
        );
        $attributes = [
            'organization_id' => (int) $sale->organization_id,
            'branch_id' => (int) $sale->branch_id,
            'expense_group_id' => $this->serviceExpenseGroupId((int) $sale->organization_id),
            'description' => $description,
            'expense_amount' => $amount,
            'expense_date' => $sale->created_at?->toDateString() ?? now()->toDateString(),
            'payment_method_id' => null,
            'recorded_by' => (int) $user->id,
            'service_sale_id' => (int) $sale->id,
            'service_line_no' => (int) $item->line_no,
        ];

        $autoPostingEnabled = $gate->enabled('accounting')
            && $this->journals->settingEnabled($gate, 'auto_post_expenses', true);
        $changed = ! $expense
            || $expense->trashed()
            || round((float) $expense->expense_amount, 2) !== $amount
            || (string) $expense->description !== $description
            || (int) $expense->branch_id !== (int) $sale->branch_id
            || (int) $expense->expense_group_id !== (int) $attributes['expense_group_id']
            || $expense->expense_date?->toDateString() !== $attributes['expense_date']
            || ($autoPostingEnabled && ! $expense->service_journal_version);

        if ($changed && $expense && ! $expense->trashed() && $expense->service_journal_version) {
            $this->reversals->reverseIfEnabled(
                $this->journalReferenceType((int) $expense->service_journal_version),
                (int) $expense->id,
                $user,
                $gate,
            );
        }

        if (! $expense) {
            $expense = Expense::create($attributes);
        } else {
            if ($expense->trashed()) {
                $expense->restore();
            }
            if ($changed) {
                $expense->service_journal_version = null;
            }
            $expense->fill($attributes)->save();
        }

        if ($changed) {
            $version = $this->postJournal($expense, $user, $gate);
            $expense->service_journal_version = $version;
            $expense->save();
        }
    }

    private function removeExpense(Expense $expense, User $user, CapabilityGate $gate): void
    {
        if ($expense->service_journal_version) {
            $this->reversals->reverseIfEnabled(
                $this->journalReferenceType((int) $expense->service_journal_version),
                (int) $expense->id,
                $user,
                $gate,
            );
        }
        $expense->delete();
    }

    private function postJournal(Expense $expense, User $user, CapabilityGate $gate): ?int
    {
        if (! $gate->enabled('accounting')
            || ! $this->journals->settingEnabled($gate, 'auto_post_expenses', true)) {
            return null;
        }

        $orgId = (int) $expense->organization_id;
        $codes = $this->posting->defaultAccountCodes($gate);
        $expenseAccount = $this->posting->resolveAccount(
            $orgId,
            $codes['operating_expense'] ?? '5300',
        );
        $payableAccount = $this->posting->resolveAccount(
            $orgId,
            $codes['ap'] ?? '2000',
        );
        if (! $expenseAccount || ! $payableAccount) {
            throw new \RuntimeException('Service expense accounting requires active expense and accounts payable accounts.');
        }

        $amount = round((float) $expense->expense_amount, 2);
        $version = $this->nextJournalVersion($orgId, (int) $expense->id);

        $posted = $this->journals->postOrQueue(
            gate: $gate,
            user: $user,
            orgId: $orgId,
            entryNumber: 'SVCEXP-'.$expense->id.'-'.$version,
            entryDate: $expense->expense_date?->toDateString() ?? now()->toDateString(),
            lines: [
                [
                    'account_id' => $expenseAccount->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'line_notes' => $expense->description ?: 'Service expense',
                ],
                [
                    'account_id' => $payableAccount->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'line_notes' => 'Accrued service expense',
                ],
            ],
            description: 'Auto journal for service expense #'.$expense->id,
            branchId: (int) $expense->branch_id,
            referenceType: $this->journalReferenceType($version),
            referenceId: (int) $expense->id,
        );

        return $posted === null ? null : $version;
    }

    private function nextJournalVersion(int $organizationId, int $expenseId): int
    {
        $references = JournalEntry::query()
            ->where('organization_id', $organizationId)
            ->where('reference_id', $expenseId)
            ->where('reference_type', 'like', 'service_sale_expense_v%')
            ->pluck('reference_type')
            ->all();

        if (DB::getSchemaBuilder()->hasTable('accounting_export_queue')) {
            $references = [
                ...$references,
                ...AccountingExportQueue::query()
                    ->where('organization_id', $organizationId)
                    ->where('reference_id', $expenseId)
                    ->where('reference_type', 'like', 'service_sale_expense_v%')
                    ->pluck('reference_type')
                    ->all(),
            ];
        }

        $versions = array_map(
            static fn (string $reference): int =>
                preg_match('/^service_sale_expense_v(\d+)$/', $reference, $matches)
                    ? (int) $matches[1]
                    : 0,
            $references,
        );

        return max($versions, 0) + 1;
    }

    private function journalReferenceType(int $version): string
    {
        return 'service_sale_expense_v'.$version;
    }

    private function serviceExpenseGroupId(int $organizationId): int
    {
        $existing = DB::table('expense_groups')
            ->where('organization_id', $organizationId)
            ->where('group_name', 'Service expenses')
            ->first(['id', 'deleted_at']);
        if ($existing) {
            if ($existing->deleted_at !== null) {
                DB::table('expense_groups')
                    ->where('id', $existing->id)
                    ->update(['deleted_at' => null]);
            }

            return (int) $existing->id;
        }

        $fallbackId = DB::table('expense_groups')
            ->where('organization_id', $organizationId)
            ->whereNull('deleted_at')
            ->whereIn('group_name', ['Other', 'General'])
            ->orderByRaw("FIELD(group_name, 'Other', 'General')")
            ->value('id');
        if ($fallbackId) {
            return (int) $fallbackId;
        }

        return (int) DB::table('expense_groups')->insertGetId([
            'group_name' => 'Service expenses',
            'organization_id' => $organizationId,
        ]);
    }
}
