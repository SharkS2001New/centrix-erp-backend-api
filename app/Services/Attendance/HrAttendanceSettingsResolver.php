<?php

namespace App\Services\Attendance;

use App\Models\Organization;
use App\Services\Cache\OrganizationCache;
use App\Services\Erp\CapabilityGate;

class HrAttendanceSettingsResolver
{
    public const CACHE_KEY = 'settings.hr_attendance.v1';

    public const CACHE_TTL_SECONDS = 300;

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return config('erp.module_settings_defaults.hr_payroll', []);
    }

    /** @return array<string, mixed> */
    public static function forOrganization(Organization $organization): array
    {
        $stored = is_array($organization->module_settings['hr_payroll'] ?? null)
            ? $organization->module_settings['hr_payroll']
            : [];

        return self::normalize(array_merge(self::defaults(), $stored));
    }

    /** @return array<string, mixed> */
    public static function forOrganizationId(int $organizationId): array
    {
        if ($organizationId <= 0) {
            return self::normalize(self::defaults());
        }

        return OrganizationCache::remember(
            $organizationId,
            self::CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            function () use ($organizationId) {
                $organization = Organization::query()->find($organizationId);

                return $organization
                    ? self::forOrganization($organization)
                    : self::normalize(self::defaults());
            },
        );
    }

    /** @return array<string, mixed> */
    public static function forGate(CapabilityGate $gate): array
    {
        return self::normalize(array_merge(
            self::defaults(),
            $gate->moduleSettings('hr_payroll'),
        ));
    }

    /** @param  array<string, mixed>  $settings */
    public static function normalize(array $settings): array
    {
        $defaults = self::defaults();
        $out = array_merge($defaults, $settings);

        $mode = $out['attendance_capture_mode'] ?? 'clock_device';
        $out['attendance_capture_mode'] = in_array($mode, ['clock_device', 'company_mobile'], true)
            ? $mode
            : 'clock_device';

        $out['company_premises_radius_metres'] = max(
            1,
            min(500, (float) ($out['company_premises_radius_metres'] ?? 5)),
        );
        $out['company_face_match_threshold'] = max(
            0.5,
            min(0.99, (float) ($out['company_face_match_threshold'] ?? 0.72)),
        );
        $out['company_fingerprint_match_threshold'] = max(
            0.5,
            min(0.99, (float) ($out['company_fingerprint_match_threshold'] ?? 0.85)),
        );
        $out['company_fingerprint_auto_enroll_on_clock'] = filter_var(
            $out['company_fingerprint_auto_enroll_on_clock'] ?? true,
            FILTER_VALIDATE_BOOLEAN,
        );

        $out['company_premises_latitude'] = self::nullableCoordinate($out['company_premises_latitude'] ?? null);
        $out['company_premises_longitude'] = self::nullableCoordinate($out['company_premises_longitude'] ?? null);

        $verification = $out['company_mobile_verification_method'] ?? 'face_or_fingerprint';
        $verification = match ($verification) {
            'device_biometric' => 'fingerprint',
            'face_or_device_biometric' => 'face_or_fingerprint',
            default => $verification,
        };
        $out['company_mobile_verification_method'] = in_array($verification, [
            'face',
            'fingerprint',
            'face_or_fingerprint',
        ], true) ? $verification : 'face_or_fingerprint';

        $out['morning_clock_in_from'] = self::normalizeClockTime($out['morning_clock_in_from'] ?? null, '08:00');
        $out['morning_clock_in_to'] = self::normalizeClockTime($out['morning_clock_in_to'] ?? null, '10:00');
        $out['lunch_clock_out_from'] = self::normalizeClockTime($out['lunch_clock_out_from'] ?? null, '12:30');
        $out['lunch_clock_out_to'] = self::normalizeClockTime($out['lunch_clock_out_to'] ?? null, '14:00');
        $out['lunch_clock_in_from'] = self::normalizeClockTime($out['lunch_clock_in_from'] ?? null, '13:00');
        $out['lunch_clock_in_to'] = self::normalizeClockTime($out['lunch_clock_in_to'] ?? null, '16:00');
        $out['evening_clock_out_from'] = self::normalizeClockTime($out['evening_clock_out_from'] ?? null, '16:00');
        $out['evening_clock_out_to'] = self::normalizeClockTime($out['evening_clock_out_to'] ?? null, '22:00');
        $out['clock_in_late_after'] = self::normalizeClockTime($out['clock_in_late_after'] ?? null, '08:15');
        $out['hikvision_agent_poll_minutes'] = max(
            1,
            min(60, (int) ($out['hikvision_agent_poll_minutes'] ?? 10)),
        );

        return $out;
    }

    public static function agentPollSecondsForOrganizationId(int $organizationId): int
    {
        return self::agentScheduleForOrganizationId($organizationId)['heartbeat_interval_seconds'];
    }

    /**
     * Heartbeat is a keepalive. Punch upload follows Admin attendance clock windows.
     *
     * @return array{
     *   timezone: string,
     *   heartbeat_interval_seconds: int,
     *   punch_poll_seconds: int,
     *   punch_lead_minutes: int,
     *   punch_lag_minutes: int,
     *   punch_windows: list<array{name: string, from: string, to: string}>,
     *   in_punch_window: bool
     * }
     */
    public static function agentScheduleForOrganizationId(int $organizationId): array
    {
        $settings = $organizationId < 1
            ? self::normalize(self::defaults())
            : self::forOrganizationId($organizationId);

        return self::agentScheduleFromSettings($settings);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{
     *   timezone: string,
     *   heartbeat_interval_seconds: int,
     *   punch_poll_seconds: int,
     *   punch_lead_minutes: int,
     *   punch_lag_minutes: int,
     *   punch_windows: list<array{name: string, from: string, to: string}>,
     *   in_punch_window: bool
     * }
     */
    public static function agentScheduleFromSettings(array $settings, mixed $now = null): array
    {
        $settings = self::normalize($settings);
        $windows = self::punchWindows($settings);

        return [
            'timezone' => \App\Support\AppTimezone::name(),
            // Keepalive for CentrixAttendanceAgent — keep ≤2 minutes so the agent stays live overnight.
            'heartbeat_interval_seconds' => max(
                60,
                min(120, (int) $settings['hikvision_agent_poll_minutes'] * 60),
            ),
            'punch_poll_seconds' => 60,
            'punch_lead_minutes' => 10,
            'punch_lag_minutes' => 20,
            'punch_windows' => $windows,
            'in_punch_window' => self::isInPunchUploadWindow($settings, $now),
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<array{name: string, from: string, to: string}>
     */
    public static function punchWindows(array $settings): array
    {
        $settings = self::normalize($settings);
        $pairs = [
            ['morning_clock_in', 'morning_clock_in_from', 'morning_clock_in_to'],
            ['lunch_clock_out', 'lunch_clock_out_from', 'lunch_clock_out_to'],
            ['lunch_clock_in', 'lunch_clock_in_from', 'lunch_clock_in_to'],
            ['evening_clock_out', 'evening_clock_out_from', 'evening_clock_out_to'],
        ];
        $out = [];
        foreach ($pairs as [$name, $fromKey, $toKey]) {
            $from = trim((string) ($settings[$fromKey] ?? ''));
            $to = trim((string) ($settings[$toKey] ?? ''));
            if ($from === '' || $to === '') {
                continue;
            }
            $out[] = ['name' => $name, 'from' => $from, 'to' => $to];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function isInPunchUploadWindow(array $settings, mixed $now = null, int $leadMinutes = 10, int $lagMinutes = 20): bool
    {
        $clock = $now === null
            ? \App\Support\AppTimezone::now()
            : (\App\Support\AppTimezone::normalize($now) ?? \App\Support\AppTimezone::now());
        $minutes = ($clock->hour * 60) + $clock->minute;

        foreach (self::punchWindows($settings) as $window) {
            if (self::minutesInExpandedWindow($minutes, $window['from'], $window['to'], $leadMinutes, $lagMinutes)) {
                return true;
            }
        }

        return false;
    }

    public static function minutesInExpandedWindow(
        int $minutes,
        string $from,
        string $to,
        int $leadMinutes = 10,
        int $lagMinutes = 20,
    ): bool {
        $start = self::clockToMinutes($from);
        $end = self::clockToMinutes($to);
        if ($start === null || $end === null) {
            return false;
        }
        $day = 24 * 60;
        $start = ($start - $leadMinutes) % $day;
        if ($start < 0) {
            $start += $day;
        }
        $end = ($end + $lagMinutes) % $day;
        if ($end < $start) {
            return $minutes >= $start || $minutes <= $end;
        }

        return $minutes >= $start && $minutes <= $end;
    }

    public static function clockToMinutes(string $hhmm): ?int
    {
        $text = self::normalizeClockTime($hhmm, '');
        if ($text === '' || preg_match('/^(\d{2}):(\d{2})$/', $text, $m) !== 1) {
            return null;
        }

        return ((int) $m[1] * 60) + (int) $m[2];
    }

    public static function normalizeClockTime(mixed $value, string $default): string
    {
        $text = trim((string) $value);
        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $text, $m) === 1) {
            $hour = max(0, min(23, (int) $m[1]));
            $minute = max(0, min(59, (int) $m[2]));

            return sprintf('%02d:%02d', $hour, $minute);
        }

        return $default;
    }

    /** @return array<int, string> */
    public static function allowedVerificationMethods(array $settings): array
    {
        $settings = self::normalize($settings);

        return match ($settings['company_mobile_verification_method']) {
            'face' => ['face'],
            'fingerprint' => ['fingerprint'],
            default => ['face', 'fingerprint'],
        };
    }

    public static function allowsFaceVerification(array $settings): bool
    {
        return in_array('face', self::allowedVerificationMethods($settings), true);
    }

    public static function allowsFingerprintVerification(array $settings): bool
    {
        return in_array('fingerprint', self::allowedVerificationMethods($settings), true);
    }

    /** @deprecated Use allowsFingerprintVerification */
    public static function allowsDeviceBiometricVerification(array $settings): bool
    {
        return self::allowsFingerprintVerification($settings);
    }

    public static function assertVerificationMethodAllowed(array $settings, string $method): void
    {
        if (! in_array($method, self::allowedVerificationMethods($settings), true)) {
            throw new \InvalidArgumentException('This verification method is not enabled for your organization.');
        }
    }

    /** @return array<string, mixed> */
    public static function companyMobilePublicConfig(array $settings, ?array $branchPremises = null): array
    {
        $normalized = self::normalize($settings);
        $hasPremises = $branchPremises !== null
            ? true
            : self::hasPremisesLocation($normalized);

        return [
            'enabled' => $normalized['attendance_capture_mode'] === 'company_mobile',
            'radius_metres' => $branchPremises['radius_metres'] ?? $normalized['company_premises_radius_metres'],
            'has_premises_location' => $hasPremises,
            'face_match_threshold' => $normalized['company_face_match_threshold'],
            'premises_latitude' => $branchPremises['latitude'] ?? $normalized['company_premises_latitude'],
            'premises_longitude' => $branchPremises['longitude'] ?? $normalized['company_premises_longitude'],
            'verification_method' => $normalized['company_mobile_verification_method'],
            'allowed_verification_methods' => self::allowedVerificationMethods($normalized),
            'allows_face_verification' => self::allowsFaceVerification($normalized),
            'allows_fingerprint_verification' => self::allowsFingerprintVerification($normalized),
            'fingerprint_match_threshold' => $normalized['company_fingerprint_match_threshold'],
            'fingerprint_auto_enroll_on_clock' => (bool) $normalized['company_fingerprint_auto_enroll_on_clock'],
            'allows_device_biometric_verification' => self::allowsFingerprintVerification($normalized),
        ];
    }

    /** @param  array<string, mixed>  $settings */
    public static function hasPremisesLocation(array $settings): bool
    {
        $settings = self::normalize($settings);

        return $settings['company_premises_latitude'] !== null
            && $settings['company_premises_longitude'] !== null;
    }

    protected static function nullableCoordinate(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return round((float) $value, 7);
    }
}
