<?php

namespace App\Console\Commands;

use App\Services\Notifications\InAppNotificationService;
use Illuminate\Console\Command;

class ClearStaleInAppNotificationsCommand extends Command
{
    protected $signature = 'erp:clear-stale-in-app-notifications
                            {--user= : Limit to one user id}
                            {--organization= : Limit to one organization id}';

    protected $description = 'Auto-clear normal in-app notifications older than 2 hours, leaving pending approvals';

    public function handle(InAppNotificationService $notifications): int
    {
        $userId = $this->option('user');
        $organizationId = $this->option('organization');
        $cleared = $notifications->expireStaleNormalNotifications(
            $userId !== null && $userId !== '' ? (int) $userId : null,
            $organizationId !== null && $organizationId !== '' ? (int) $organizationId : null,
        );

        $this->info("Cleared {$cleared} stale notification(s).");

        return self::SUCCESS;
    }
}
