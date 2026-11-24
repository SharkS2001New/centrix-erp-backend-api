<?php

namespace App\Console\Commands;

use App\Models\Driving\DrivingLesson;
use App\Models\Driving\DrivingNotification;
use App\Models\Organization;
use App\Services\Driving\DrivingSchoolService;
use App\Services\Erp\CapabilityGate;
use Illuminate\Console\Command;

class SendDrivingRemindersCommand extends Command
{
    protected $signature = 'erp:send-driving-reminders';

    protected $description = 'Queue SMS reminders for upcoming driving lessons based on each school\'s reminder window';

    public function handle(DrivingSchoolService $driving): int
    {
        $queued = 0;
        $skipped = 0;
        $sent = 0;
        $failed = 0;

        Organization::query()
            ->where('is_active', true)
            ->cursor()
            ->each(function (Organization $org) use ($driving, &$queued, &$skipped, &$sent, &$failed) {
                if (! app(CapabilityGate::class)->forOrganization($org)->enabled('driving')) {
                    return;
                }

                $settings = is_array($org->module_settings) ? ($org->module_settings['driving'] ?? []) : [];
                if (($settings['sms_enabled'] ?? true) === false) {
                    return;
                }

                $hours = max(1, min(168, (int) ($settings['reminder_hours'] ?? 24)));
                $windowEnd = now()->addHours($hours);

                DrivingLesson::query()
                    ->with(['student:id,full_name,phone'])
                    ->where('organization_id', $org->id)
                    ->where('status', 'scheduled')
                    ->whereBetween('starts_at', [now(), $windowEnd])
                    ->orderBy('starts_at')
                    ->each(function (DrivingLesson $lesson) use ($driving, $org, &$queued, &$skipped) {
                        if (! $lesson->student) {
                            return;
                        }

                        $exists = DrivingNotification::query()
                            ->where('organization_id', $org->id)
                            ->where('template', 'lesson_reminder')
                            ->where('subject_type', 'lesson')
                            ->where('subject_id', $lesson->id)
                            ->exists();

                        if ($exists) {
                            $skipped++;

                            return;
                        }

                        $when = $lesson->starts_at?->format('D d M, H:i');
                        $driving->queueNotice(
                            $org->id,
                            $lesson->student_id,
                            'lesson_reminder',
                            "Hi {$lesson->student->full_name}, reminder of your {$lesson->lesson_type} lesson on {$when}. Reply to reschedule.",
                            'lesson',
                            $lesson->id,
                        );
                        $queued++;
                    });

                $result = $driving->dispatchQueuedNotices($org);
                $sent += $result['sent'];
                $failed += $result['failed'];
            });

        $this->info("Driving reminders: queued={$queued} skipped={$skipped} sent={$sent} failed={$failed}");

        return self::SUCCESS;
    }
}
