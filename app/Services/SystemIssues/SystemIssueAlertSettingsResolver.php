<?php

namespace App\Services\SystemIssues;

use App\Models\Organization;

class SystemIssueAlertSettingsResolver
{
    public const MODULE_KEY = 'system_issue_alerts';

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'email_digest_enabled' => true,
            'digest_email' => trim((string) config('system_issues.digest_email', '')),
            'instant_email_enabled' => false,
            'whatsapp_instant_enabled' => false,
            'whatsapp_number' => '',
        ];
    }

    public static function platformOrganization(bool $refresh = false): ?Organization
    {
        static $organization = null;
        static $resolved = false;

        if ($refresh) {
            $resolved = false;
            $organization = null;
        }

        if ($resolved) {
            return $organization;
        }

        $resolved = true;
        $organization = Organization::query()
            ->where('company_code', config('erp.platform_company_code', 'PLATFORM'))
            ->first();

        return $organization;
    }

    /** @return array<string, mixed> */
    public static function forPlatform(): array
    {
        $org = self::platformOrganization();
        $stored = is_array($org?->module_settings[self::MODULE_KEY] ?? null)
            ? $org->module_settings[self::MODULE_KEY]
            : [];

        return self::normalize(array_merge(self::defaults(), $stored));
    }

    /** @return array<string, mixed> */
    public static function describe(): array
    {
        $settings = self::forPlatform();

        return [
            'scope' => 'platform',
            'settings' => $settings,
            'effective' => [
                'digest_emails' => self::digestEmails(),
                'digest_email' => self::digestEmail(),
                'whatsapp_number_e164' => self::whatsappNumberE164(),
                'email_digest_enabled' => (bool) $settings['email_digest_enabled'],
                'instant_email_enabled' => (bool) $settings['instant_email_enabled'],
                'whatsapp_instant_enabled' => (bool) $settings['whatsapp_instant_enabled'],
            ],
            'delivery' => self::deliverySnapshot(),
            'hints' => [
                'digest' => 'Daily email with the full open / acknowledged list.',
                'instant_whatsapp' => 'Instant WhatsApp for high-priority repeats, brand-new fingerprints, and user reports.',
                'instant_email' => 'Optional instant email for the same events as WhatsApp.',
                'from' => 'Alerts send through Platform → Email delivery → Notifications (not mailbox SMTP).',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function deliverySnapshot(): array
    {
        $auth = \App\Services\Platform\PlatformMailSettingsResolver::resolveForAuth();
        $from = trim((string) ($auth['from_address'] ?? ''));
        if ($from === '' || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            $from = trim((string) config('mail.from.address', ''));
        }

        return [
            'from_address' => filter_var($from, FILTER_VALIDATE_EMAIL) ? $from : '',
            'from_name' => trim((string) ($auth['from_name'] ?? 'Centrix')) ?: 'Centrix',
            'smtp_host' => trim((string) ($auth['smtp_host'] ?? '')),
            'ready' => \App\Services\Platform\PlatformMailSettingsResolver::canDeliverAuthMail(),
            'to_emails' => self::digestEmails(),
            'to_email' => self::digestEmail(),
        ];
    }

    /**
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    public static function save(array $incoming): array
    {
        $org = self::platformOrganization();
        if (! $org) {
            abort(503, 'Platform organization is not configured.');
        }

        $moduleSettings = $org->module_settings ?? [];
        $current = self::forPlatform();
        if (array_key_exists('digest_email', $incoming) && ! array_key_exists('digest_emails', $incoming)) {
            $incoming['digest_emails'] = self::normalizeEmailList($incoming['digest_email']);
        }
        $moduleSettings[self::MODULE_KEY] = self::normalize(array_merge($current, $incoming));
        $org->update(['module_settings' => $moduleSettings]);
        self::platformOrganization(refresh: true);

        return self::describe();
    }

    /** @return list<string> */
    public static function digestEmails(): array
    {
        $settings = self::forPlatform();
        $emails = self::normalizeEmailList($settings['digest_emails'] ?? []);

        return $emails !== []
            ? $emails
            : self::normalizeEmailList(config('system_issues.digest_email', ''));
    }

    public static function digestEmail(): string
    {
        return self::digestEmails()[0] ?? '';
    }

    public static function whatsappNumberE164(): ?string
    {
        $raw = trim((string) (self::forPlatform()['whatsapp_number'] ?? ''));
        if ($raw === '') {
            return null;
        }

        return \App\Support\PhoneNumber::toE164(
            $raw,
            (string) config('whatsapp.default_country_code', '254'),
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public static function normalize(array $settings): array
    {
        $emails = array_key_exists('digest_emails', $settings)
            ? self::normalizeEmailList($settings['digest_emails'])
            : self::normalizeEmailList($settings['digest_email'] ?? '');

        return [
            'email_digest_enabled' => (bool) ($settings['email_digest_enabled'] ?? true),
            'digest_emails' => $emails,
            'digest_email' => $emails[0] ?? '',
            'instant_email_enabled' => (bool) ($settings['instant_email_enabled'] ?? false),
            'whatsapp_instant_enabled' => (bool) ($settings['whatsapp_instant_enabled'] ?? false),
            'whatsapp_number' => trim((string) ($settings['whatsapp_number'] ?? '')),
        ];
    }

    /**
     * @return list<string>
     */
    private static function normalizeEmailList(mixed $value): array
    {
        $values = is_array($value)
            ? $value
            : preg_split('/[\s,;]+/', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY);

        return collect($values ?: [])
            ->map(fn ($email) => strtolower(trim((string) $email)))
            ->filter(fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();
    }
}
