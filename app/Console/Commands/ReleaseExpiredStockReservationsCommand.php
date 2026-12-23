<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesInventory;
use Illuminate\Console\Command;

class ReleaseExpiredStockReservationsCommand extends Command
{
    use HandlesInventory;

    protected $signature = 'erp:release-expired-stock-reservations';

    protected $description = 'Release stock reservations past their expiry time, plus holds left on cancelled sales or missing carts';

    public function handle(): int
    {
        $expired = $this->releaseExpiredReservations();
        $orphaned = $this->releaseOrphanedStockReservations();

        $this->info("Released {$expired} expired and {$orphaned} orphaned stock reservation(s).");

        return self::SUCCESS;
    }
}
