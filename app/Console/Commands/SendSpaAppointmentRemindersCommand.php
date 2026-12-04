<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\Organization;
use App\Models\Spa\SpaAppointment;
use App\Services\Notifications\AfricasTalkingSmsService;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendSpaAppointmentRemindersCommand extends Command
{
    protected $signature = 'erp:send-spa-appointment-reminders';

    protected $description = 'Send reminders for appointments starting within 30 minutes';

    public function handle(
        InAppNotificationService $notifications,
        AfricasTalkingSmsService $sms,
    ): int {
        $sent = 0;
        SpaAppointment::query()
            ->whereIn('status', ['scheduled', 'checked_in'])
            ->whereNull('reminder_sent_at')
            ->whereBetween('starts_at', [now(), now()->addMinutes(30)])
            ->orderBy('starts_at')
            ->chunkById(100, function ($appointments) use ($notifications, $sms, &$sent) {
                foreach ($appointments as $appointment) {
                    $didSend = DB::transaction(function () use ($appointment, $notifications, $sms) {
                        $locked = SpaAppointment::query()
                            ->whereKey($appointment->id)
                            ->lockForUpdate()
                            ->first();
                        if (! $locked || $locked->reminder_sent_at) {
                            return false;
                        }

                        $staff = $locked->staff_id
                            ? Employee::query()->whereKey($locked->staff_id)->with('user')->first()
                            : null;
                        $recipient = $staff?->user;
                        $smsSent = false;
                        $organization = Organization::query()->find($locked->organization_id);
                        if ($organization && trim((string) $locked->customer_phone) !== '') {
                            $smsSent = $sms->send(
                                $organization,
                                (string) $locked->customer_phone,
                                'Reminder: '.$locked->customer_name.' has an appointment at '
                                    .$locked->starts_at?->format('D, H:i').'.',
                            );
                        }
                        if ($recipient && $recipient->is_active) {
                            $notifications->createForUser($recipient, [
                                'type' => 'spa_reminder',
                                'severity' => 'info',
                                'title' => 'Upcoming appointment',
                                'message' => $locked->customer_name.' is booked for '.$locked->starts_at?->format('D, H:i').'.',
                                'action_url' => '/spa?tab=bookings',
                            ]);
                        }
                        $locked->update(['reminder_sent_at' => now()]);

                        return ($recipient !== null && $recipient->is_active) || $smsSent;
                    });
                    if ($didSend) {
                        $sent++;
                    }
                }
            });

        $this->info("SPA appointment reminders sent: {$sent}");

        return self::SUCCESS;
    }
}
