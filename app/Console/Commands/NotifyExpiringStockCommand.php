<?php

namespace App\Console\Commands;

use App\Models\InAppNotification;
use App\Models\StockReceiptLotBalance;
use App\Models\User;
use App\Services\Auth\UserPermissionService;
use App\Services\Inventory\ExpiringBatchService;
use App\Services\Notifications\InAppNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class NotifyExpiringStockCommand extends Command
{
    protected $signature = 'erp:notify-expiring-stock {--organization= : Limit to one organization id}';

    protected $description = 'Notify inventory users about expired and soon-to-expire batches that still have stock';

    public function handle(
        ExpiringBatchService $expiring,
        UserPermissionService $permissions,
        InAppNotificationService $notifications,
    ): int {
        $today = Carbon::today();
        $horizon = $today->copy()->addDays(30);
        $balances = StockReceiptLotBalance::query()
            ->with('receipt')
            ->where('quantity_on_hand', '>', 0)
            ->whereNull('cleared_at')
            ->whereHas('receipt', fn ($receipt) => $receipt
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<=', $horizon->toDateString()))
            ->when(
                $this->option('organization'),
                fn ($query, $organizationId) => $query->where('organization_id', (int) $organizationId),
            )
            ->get()
            ->groupBy('organization_id');

        $notified = 0;
        foreach ($balances as $organizationId => $organizationBalances) {
            if (! $expiring->batchTrackingEnabled((int) $organizationId)) {
                continue;
            }

            $recipients = collect(['inventory.view', 'inventory.receipts.view', 'inventory.manage'])
                ->flatMap(fn ($permission) => $permissions->usersWithPermission((int) $organizationId, $permission))
                ->unique('id')
                ->values();
            if ($recipients->isEmpty()) {
                $recipients = User::query()
                    ->where('organization_id', (int) $organizationId)
                    ->where('is_active', true)
                    ->where('is_admin', true)
                    ->get();
            }

            foreach ($recipients as $recipient) {
                $visibleBalances = $organizationBalances;
                if ((int) ($recipient->branch_id ?? 0) > 0) {
                    $visibleBalances = $visibleBalances
                        ->where('branch_id', (int) $recipient->branch_id)
                        ->values();
                }
                if ($visibleBalances->isEmpty()) {
                    continue;
                }

                $alreadyNotified = InAppNotification::query()
                    ->where('organization_id', (int) $organizationId)
                    ->where('user_id', (int) $recipient->id)
                    ->where('title', 'Inventory expiry alert')
                    ->where('action_url', '/inventory/expiring')
                    ->whereDate('created_at', $today->toDateString())
                    ->exists();
                if ($alreadyNotified) {
                    continue;
                }

                $expiredCount = $visibleBalances->filter(
                    fn (StockReceiptLotBalance $balance) => $balance->receipt?->expiry_date?->lt($today),
                )->count();
                $expiringCount = $visibleBalances->count() - $expiredCount;
                $notifications->createForUser($recipient, [
                    'organization_id' => (int) $organizationId,
                    'type' => 'alert',
                    'severity' => $expiredCount > 0 ? 'danger' : 'warning',
                    'title' => 'Inventory expiry alert',
                    'message' => "{$expiredCount} expired and {$expiringCount} batch(es) expiring within 30 days still have stock.",
                    'action_url' => '/inventory/expiring',
                ]);
                $notified++;
            }
        }

        $this->info("Sent {$notified} inventory expiry alert(s).");

        return self::SUCCESS;
    }
}
