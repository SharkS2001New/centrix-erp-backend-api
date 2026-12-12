<?php

namespace App\Services\Platform;

use App\Models\Organization;
use App\Models\PlatformMailMessage;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class PlatformMailSettingsResolver
{
    public const SETTINGS_KEY = 'platform_mail';

    /** Outbound kinds that use notification SMTP (not a mailbox). */
    public const NOTIFICATION_KINDS = [
        'two_factor',
        'email_verification',
        'system_issue_alert',
        'system_issue_digest',
    ];

    /** @return list<string> */
    public static function accountFieldKeys(): array
    {
        return [
            'label', 'enabled', 'from_name', 'from_address', 'reply_to', 'noreply_address',
            'smtp_host', 'smtp_port', 'smtp_username', 'smtp_encryption', 'smtp_password',
            'imap_enabled', 'imap_host', 'imap_port', 'imap_username', 'imap_encryption',
            'imap_mailbox', 'imap_sync_filter', 'imap_password',
        ];
    }

    public static function platformOrganization(): ?Organization
    {
        return Organization::query()
            ->where('company_code', config('erp.platform_company_code', 'PLATFORM'))
            ->first();
    }

    /** @return array<string, mixed> */
    public static function accountDefaults(): array
    {
        return [
            'id' => '',
            'label' => 'Primary',
            'is_default' => true,
            'enabled' => false,
            'from_name' => 'ALPAC SOFTWARE SOLUTIONS',
            'from_address' => 'alpacke.tech@gmail.com',
            'reply_to' => 'alpacke.tech@gmail.com',
            'noreply_address' => '',
            'smtp_host' => '',
            'smtp_port' => 587,
            'smtp_username' => '',
            'smtp_encryption' => 'tls',
            'smtp_password_set' => false,
            'imap_enabled' => false,
            'imap_host' => '',
            'imap_port' => 993,
            'imap_username' => '',
            'imap_encryption' => 'ssl',
            'imap_mailbox' => 'INBOX',
            'imap_sync_filter' => 'primary',
            'imap_password_set' => false,
        ];
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return array_merge(self::accountDefaults(), [
            'imap_extension_available' => extension_loaded('imap'),
            'contract_email_subject' => 'Centrix ERP {kind}: {title}',
            'contract_email_body' => "Dear {customer_name},\n\nPlease find attached your Centrix ERP {kind} ({reference}).\n\nFirst payment: {first_payment}\nRenewal: {renewal_payment}\n\nIf you have questions, reply to this email.\n\nRegards,\n{from_name}",
            'auth_mail_use_dedicated' => false,
            'auth_from_name' => '',
            'auth_from_address' => '',
            'auth_smtp_host' => '',
            'auth_smtp_port' => 587,
            'auth_smtp_username' => '',
            'auth_smtp_encryption' => 'tls',
            'auth_smtp_password_set' => false,
            'subscription_reminder_enabled' => false,
            'subscription_reminder_days' => '30,14,7,0',
            'renewal_email_subject' => 'Centrix ERP licence renewal reminder — {company_code}',
            'renewal_email_body' => "Dear {customer_name},\n\nYour Centrix ERP licence for {company_code} ({plan_name}) expires on {expires_on} ({days_remaining} day(s) remaining).\n\nPlease find attached invoice {invoice_number} for {total} to renew your subscription.\n\nIf you have already paid, you can ignore this message.\n\nRegards,\n{from_name}",
            'renewal_invoice_design_id' => 'modern',
            'renewal_invoice_saved_template_id' => null,
            'accounts' => [],
            'active_account_id' => null,
        ]);
    }

    /** @return array<string, mixed> */
    public static function rawStored(): array
    {
        $org = self::platformOrganization();

        return is_array($org?->module_settings[self::SETTINGS_KEY] ?? null)
            ? $org->module_settings[self::SETTINGS_KEY]
            : [];
    }

    /**
     * Ensure accounts[] exists; migrate legacy flat SMTP/IMAP into the first account.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public static function ensureAccounts(array $stored): array
    {
        $accounts = $stored['accounts'] ?? null;
        if (! array_key_exists('accounts', $stored)) {
            $id = (string) Str::uuid();
            $account = self::accountDefaults();
            $account['id'] = $id;
            foreach (self::accountFieldKeys() as $key) {
                if ($key === 'label') {
                    continue;
                }
                if (array_key_exists($key, $stored)) {
                    $account[$key] = $stored[$key];
                }
            }
            $label = trim((string) ($account['from_address'] ?? ''));
            $account['label'] = $label !== '' ? $label : 'Primary';
            $account['is_default'] = true;
            $stored['accounts'] = [$account];
            $stored['active_account_id'] = $id;
        } elseif (! is_array($accounts) || $accounts === []) {
            $stored['accounts'] = [];
            $stored['active_account_id'] = null;
        } else {
            $normalized = [];
            foreach ($accounts as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $account = array_merge(self::accountDefaults(), $row);
                if (trim((string) ($account['id'] ?? '')) === '') {
                    $account['id'] = (string) Str::uuid();
                }
                if (trim((string) ($account['label'] ?? '')) === '') {
                    $from = trim((string) ($account['from_address'] ?? ''));
                    $account['label'] = $from !== '' ? $from : ('Mailbox '.($index + 1));
                }
                $normalized[] = $account;
            }
            if ($normalized === []) {
                $stored['accounts'] = [];
                $stored['active_account_id'] = null;

                return $stored;
            }
            $hasDefault = false;
            foreach ($normalized as $i => $account) {
                if (! empty($account['is_default'])) {
                    if ($hasDefault) {
                        $normalized[$i]['is_default'] = false;
                    } else {
                        $hasDefault = true;
                    }
                }
            }
            if (! $hasDefault) {
                $normalized[0]['is_default'] = true;
            }
            $stored['accounts'] = $normalized;
            $active = (string) ($stored['active_account_id'] ?? '');
            $ids = array_column($normalized, 'id');
            if ($active === '' || ! in_array($active, $ids, true)) {
                $default = collect($normalized)->firstWhere('is_default', true) ?? $normalized[0];
                $stored['active_account_id'] = $default['id'];
            }
        }

        return $stored;
    }

    /**
     * @param  array<string, mixed>  $account
     * @return array<string, mixed>
     */
    public static function sanitizeAccount(array $account): array
    {
        $out = array_merge(self::accountDefaults(), $account);
        $out['smtp_password_set'] = ! empty($account['smtp_password']);
        $out['imap_password_set'] = ! empty($account['imap_password']);
        $out['smtp_port'] = (int) ($out['smtp_port'] ?? 587);
        $out['imap_port'] = (int) ($out['imap_port'] ?? 993);
        $out['enabled'] = (bool) ($out['enabled'] ?? false);
        $out['imap_enabled'] = (bool) ($out['imap_enabled'] ?? false);
        $out['is_default'] = (bool) ($out['is_default'] ?? false);

        $from = trim((string) ($out['from_address'] ?? ''));
        $smtpHost = trim((string) ($out['smtp_host'] ?? ''));
        $out['outbound_ready'] = $out['enabled']
            && $smtpHost !== ''
            && $from !== ''
            && str_contains($from, '@');

        $imapHost = trim((string) ($out['imap_host'] ?? ''));
        $imapUser = trim((string) ($out['imap_username'] ?? ''))
            ?: trim((string) ($out['smtp_username'] ?? ''));
        $hasImapSecret = $out['imap_password_set'] || $out['smtp_password_set'];
        $out['inbox_sync_ready'] = $out['imap_enabled']
            && extension_loaded('imap')
            && $imapHost !== ''
            && $imapUser !== ''
            && $hasImapSecret;

        // SMTP-only is a supported mode when IMAP is off or the provider blocks IMAP.
        $out['mail_mode'] = $out['imap_enabled'] ? 'smtp_and_imap' : 'smtp_only';

        unset($out['smtp_password'], $out['imap_password']);

        return $out;
    }

    /**
     * Suggest IMAP host/port/user from SMTP when IMAP fields are empty.
     *
     * @param  array<string, mixed>  $account
     * @return array<string, mixed>
     */
    public static function prefillImapFromSmtp(array $account): array
    {
        $smtpHost = strtolower(trim((string) ($account['smtp_host'] ?? '')));
        $smtpUser = trim((string) ($account['smtp_username'] ?? ''));
        $from = trim((string) ($account['from_address'] ?? ''));

        if (trim((string) ($account['imap_host'] ?? '')) === '' && $smtpHost !== '') {
            $account['imap_host'] = self::suggestImapHostFromSmtp($smtpHost);
        } elseif (trim((string) ($account['imap_host'] ?? '')) !== '') {
            // Correct common mistakes (SMTP host pasted into IMAP, Zoho Pro hosts, etc.).
            $account['imap_host'] = self::normalizeImapHost((string) $account['imap_host']);
        }

        if (empty($account['imap_port'])) {
            $account['imap_port'] = 993;
        }
        if (trim((string) ($account['imap_encryption'] ?? '')) === '') {
            $account['imap_encryption'] = 'ssl';
        }
        if (trim((string) ($account['imap_mailbox'] ?? '')) === '') {
            $account['imap_mailbox'] = 'INBOX';
        }
        // Gmail "Updates" / "Primary" are tabs, not IMAP folders — always sync from INBOX.
        $mailboxName = trim((string) ($account['imap_mailbox'] ?? 'INBOX'));
        if (preg_match('/^(updates|primary|social|promotions|forums)$/i', $mailboxName)
            || preg_match('/\[Gmail\]\/(Updates|Primary|Social|Promotions|Forums)/i', $mailboxName)) {
            $account['imap_mailbox'] = 'INBOX';
        }
        $filter = strtolower(trim((string) ($account['imap_sync_filter'] ?? 'primary')));
        if (! in_array($filter, ['primary', 'updates', 'all'], true)) {
            $account['imap_sync_filter'] = 'primary';
        }
        if (trim((string) ($account['imap_username'] ?? '')) === '') {
            // Zoho / Gmail require the full email address as the IMAP username.
            $account['imap_username'] = $smtpUser !== '' ? $smtpUser : $from;
        }

        return $account;
    }

    public static function suggestImapHostFromSmtp(string $smtpHost): string
    {
        $smtpHost = strtolower(trim($smtpHost));

        return self::normalizeImapHost(match (true) {
            $smtpHost === 'smtp.office365.com', $smtpHost === 'smtp-mail.outlook.com' => 'outlook.office365.com',
            str_contains($smtpHost, 'gmail.com'), str_contains($smtpHost, 'googlemail.com') => 'imap.gmail.com',
            str_starts_with($smtpHost, 'smtppro.') => 'imappro.'.substr($smtpHost, strlen('smtppro.')),
            str_starts_with($smtpHost, 'smtp.') => 'imap.'.substr($smtpHost, strlen('smtp.')),
            default => $smtpHost,
        });
    }

    public static function normalizeImapHost(string $host): string
    {
        $host = strtolower(trim($host));
        $map = [
            'smtp.zoho.com' => 'imap.zoho.com',
            'smtp.zoho.eu' => 'imap.zoho.eu',
            'smtp.zoho.in' => 'imap.zoho.in',
            'smtp.zoho.com.au' => 'imap.zoho.com.au',
            'smtppro.zoho.com' => 'imappro.zoho.com',
            'smtppro.zoho.eu' => 'imappro.zoho.eu',
            'smtppro.zoho.in' => 'imappro.zoho.in',
            'smtppro.zoho.com.au' => 'imappro.zoho.com.au',
        ];

        if (isset($map[$host])) {
            return $map[$host];
        }
        if (str_starts_with($host, 'smtppro.')) {
            return 'imappro.'.substr($host, strlen('smtppro.'));
        }
        if (str_starts_with($host, 'smtp.') && str_contains($host, 'zoho.')) {
            return 'imap.'.substr($host, strlen('smtp.'));
        }

        return $host;
    }

    public static function isZohoMailHost(?string $host): bool
    {
        $host = strtolower(trim((string) $host));

        return $host !== '' && str_contains($host, 'zoho.');
    }

    /** @return array<string, mixed>|null */
    public static function findAccount(array $stored, ?string $accountId = null): ?array
    {
        $stored = self::ensureAccounts($stored);
        $accounts = $stored['accounts'];
        $id = $accountId !== null && $accountId !== ''
            ? $accountId
            : (string) ($stored['active_account_id'] ?? '');

        foreach ($accounts as $account) {
            if ((string) ($account['id'] ?? '') === $id) {
                return $account;
            }
        }

        foreach ($accounts as $account) {
            if (! empty($account['is_default'])) {
                return $account;
            }
        }

        return $accounts[0] ?? null;
    }

    /** @return array<string, mixed> */
    public static function resolve(?string $accountId = null): array
    {
        $defaults = self::defaults();
        $raw = self::rawStored();
        $needsPersist = ! array_key_exists('accounts', $raw);
        $stored = self::ensureAccounts($raw);
        if ($needsPersist) {
            $org = self::platformOrganization();
            if ($org) {
                $settings = $org->module_settings ?? [];
                $settings[self::SETTINGS_KEY] = $stored;
                $org->module_settings = $settings;
                $org->save();
            }
        }
        $account = self::findAccount($stored, $accountId);
        if ($account === null && ($stored['accounts'] ?? []) === []) {
            $account = array_merge(self::accountDefaults(), [
                'id' => '',
                'label' => '',
                'is_default' => false,
                'enabled' => false,
                'from_name' => '',
                'from_address' => '',
                'reply_to' => '',
                'imap_enabled' => false,
            ]);
        } elseif ($account === null) {
            $account = self::accountDefaults();
        }
        $safeAccount = self::sanitizeAccount($account);

        $merged = array_merge($defaults, $stored, $safeAccount);
        $merged['accounts'] = array_map(
            fn ($row) => self::sanitizeAccount(is_array($row) ? $row : []),
            $stored['accounts'] ?? []
        );
        $merged['active_account_id'] = $stored['active_account_id'] ?? $safeAccount['id'];
        $merged['account_id'] = $safeAccount['id'];
        $merged['smtp_password_set'] = $safeAccount['smtp_password_set'];
        $merged['imap_password_set'] = $safeAccount['imap_password_set'];
        $merged['auth_smtp_password_set'] = ! empty($stored['auth_smtp_password']);
        $merged['imap_extension_available'] = extension_loaded('imap');
        unset(
            $merged['smtp_password'],
            $merged['imap_password'],
            $merged['auth_smtp_password'],
        );

        return $merged;
    }

    /**
     * Whether this send uses notification SMTP (2FA, verification, system alerts).
     *
     * @param  array<string, mixed>  $meta
     */
    public static function isNotificationMail(string $kind, array $meta = []): bool
    {
        return (bool) ($meta['no_reply'] ?? false)
            || in_array($kind, self::NOTIFICATION_KINDS, true);
    }

    /**
     * Effective settings for 2FA, email-verification, and system-alert mail.
     * Uses dedicated notification SMTP when configured; otherwise falls back to a mailbox.
     *
     * @return array<string, mixed>
     */
    public static function resolveForAuth(): array
    {
        $main = self::resolve();
        $stored = self::ensureAccounts(self::rawStored());
        $host = trim((string) ($stored['auth_smtp_host'] ?? ''));

        if ($host === '') {
            $from = trim((string) ($main['noreply_address'] ?? ''));
            if ($from === '') {
                $base = trim((string) ($main['from_address'] ?? ''));
                $from = $base !== '' && str_contains($base, '@')
                    ? 'noreply@'.strtolower(explode('@', $base, 2)[1])
                    : $base;
            }

            return array_merge($main, [
                'auth_profile' => 'default',
                'from_name' => $main['from_name'] ?? 'Centrix',
                'from_address' => $from !== '' ? $from : ($main['from_address'] ?? ''),
                'reply_to' => '',
                'no_reply' => true,
            ]);
        }

        $fromName = trim((string) ($stored['auth_from_name'] ?? '')) ?: (string) ($main['from_name'] ?? 'Centrix');
        $fromAddress = trim((string) ($stored['auth_from_address'] ?? ''))
            ?: trim((string) ($stored['auth_smtp_username'] ?? ''))
            ?: (string) ($main['noreply_address'] ?? $main['from_address'] ?? '');
        $username = trim((string) ($stored['auth_smtp_username'] ?? ''));

        return array_merge($main, [
            'auth_profile' => 'auth',
            'enabled' => true,
            'from_name' => $fromName !== '' ? $fromName : 'Centrix',
            'from_address' => $fromAddress,
            'reply_to' => '',
            'smtp_host' => $host,
            'smtp_port' => (int) ($stored['auth_smtp_port'] ?? 587),
            'smtp_username' => $username !== '' ? $username : $fromAddress,
            'smtp_encryption' => (string) ($stored['auth_smtp_encryption'] ?? 'tls'),
            'smtp_password' => $stored['auth_smtp_password'] ?? null,
            'no_reply' => true,
        ]);
    }

    /** Whether 2FA / verification emails can actually be sent right now. */
    public static function canDeliverAuthMail(): bool
    {
        $settings = self::resolveForAuth();
        if (! ($settings['enabled'] ?? false)) {
            return false;
        }

        $from = trim((string) ($settings['from_address'] ?? ''));
        $host = trim((string) ($settings['smtp_host'] ?? ''));

        return $from !== '' && str_contains($from, '@') && $host !== '';
    }

    /** @param  array<string, mixed>  $data */
    public static function save(array $data): array
    {
        $org = self::platformOrganization();
        if (! $org) {
            abort(422, 'PLATFORM organization not found.');
        }

        $settings = $org->module_settings ?? [];
        $current = self::ensureAccounts(
            is_array($settings[self::SETTINGS_KEY] ?? null) ? $settings[self::SETTINGS_KEY] : []
        );

        foreach ([
            'contract_email_subject', 'contract_email_body',
            'auth_mail_use_dedicated', 'auth_from_name', 'auth_from_address',
            'auth_smtp_host', 'auth_smtp_port', 'auth_smtp_username', 'auth_smtp_encryption',
            'subscription_reminder_enabled', 'subscription_reminder_days',
            'renewal_email_subject', 'renewal_email_body',
            'renewal_invoice_design_id', 'renewal_invoice_saved_template_id',
            'active_account_id',
        ] as $key) {
            if (array_key_exists($key, $data)) {
                $current[$key] = $data[$key];
            }
        }
        if (! empty($data['auth_smtp_password'])) {
            $current['auth_smtp_password'] = $data['auth_smtp_password'];
        }
        if (trim((string) ($current['auth_smtp_host'] ?? '')) !== '') {
            $current['auth_mail_use_dedicated'] = true;
        }

        if (! empty($data['add_account']) && is_array($data['add_account'])) {
            $new = array_merge(self::accountDefaults(), $data['add_account']);
            $new['id'] = (string) Str::uuid();
            $new['is_default'] = false;
            if (trim((string) ($new['label'] ?? '')) === '') {
                $from = trim((string) ($new['from_address'] ?? ''));
                $new['label'] = $from !== '' ? $from : ('Mailbox '.(count($current['accounts']) + 1));
            }
            if (! empty($data['prefill_imap_from_smtp'])) {
                $new = self::prefillImapFromSmtp($new);
            }
            $current['accounts'][] = $new;
            $current['active_account_id'] = $new['id'];
        }

        if (! empty($data['remove_account_id'])) {
            $removeId = (string) $data['remove_account_id'];
            $remaining = array_values(array_filter(
                $current['accounts'],
                fn ($row) => (string) ($row['id'] ?? '') !== $removeId
            ));
            if ($remaining === []) {
                $current['accounts'] = [];
                $current['active_account_id'] = null;
                foreach (self::accountFieldKeys() as $key) {
                    unset($current[$key]);
                }
                $current['enabled'] = false;
                $current['imap_enabled'] = false;
                $current['from_name'] = '';
                $current['from_address'] = '';
                $current['reply_to'] = '';
                // Clear the sidebar badge; history rows stay but are no longer "unread".
                PlatformMailMessage::query()
                    ->where('folder', 'inbox')
                    ->whereNull('read_at')
                    ->update(['read_at' => now()]);
            } else {
                $hadDefault = collect($current['accounts'])->contains(
                    fn ($row) => (string) ($row['id'] ?? '') === $removeId && ! empty($row['is_default'])
                );
                if ($hadDefault) {
                    $remaining[0]['is_default'] = true;
                }
                $current['accounts'] = $remaining;
                if ((string) ($current['active_account_id'] ?? '') === $removeId) {
                    $default = collect($remaining)->firstWhere('is_default', true) ?? $remaining[0];
                    $current['active_account_id'] = $default['id'];
                }
            }
        }

        if (! empty($data['set_default_account_id'])) {
            $defaultId = (string) $data['set_default_account_id'];
            foreach ($current['accounts'] as $i => $row) {
                $current['accounts'][$i]['is_default'] = (string) ($row['id'] ?? '') === $defaultId;
            }
        }

        $editId = (string) ($data['account_id'] ?? $current['active_account_id'] ?? '');
        $accountIndex = null;
        foreach ($current['accounts'] as $i => $row) {
            if ((string) ($row['id'] ?? '') === $editId) {
                $accountIndex = $i;
                break;
            }
        }
        if ($accountIndex === null && isset($current['accounts'][0])) {
            $accountIndex = 0;
            $editId = (string) $current['accounts'][0]['id'];
        }

        if ($accountIndex !== null) {
            $account = $current['accounts'][$accountIndex];
            foreach ([
                'label', 'enabled', 'from_name', 'from_address', 'reply_to', 'noreply_address',
                'smtp_host', 'smtp_port', 'smtp_username', 'smtp_encryption',
                'imap_enabled', 'imap_host', 'imap_port', 'imap_username', 'imap_encryption', 'imap_mailbox',
                'imap_sync_filter',
            ] as $key) {
                if (array_key_exists($key, $data)) {
                    $account[$key] = $data[$key];
            }
        }
        if (! empty($data['smtp_password'])) {
                $account['smtp_password'] = $data['smtp_password'];
        }
        if (! empty($data['imap_password'])) {
                $account['imap_password'] = $data['imap_password'];
            }
            if (! empty($data['prefill_imap_from_smtp'])) {
                $account = self::prefillImapFromSmtp($account);
            }
            if (trim((string) ($account['label'] ?? '')) === '') {
                $from = trim((string) ($account['from_address'] ?? ''));
                $account['label'] = $from !== '' ? $from : 'Mailbox';
            }
            $current['accounts'][$accountIndex] = $account;
            $current['active_account_id'] = $editId;

            $defaultAccount = collect($current['accounts'])->firstWhere('is_default', true)
                ?? $current['accounts'][0];
            foreach (self::accountFieldKeys() as $key) {
                if ($key === 'label') {
                    continue;
                }
                if (array_key_exists($key, $defaultAccount)) {
                    $current[$key] = $defaultAccount[$key];
                }
            }
        }

        $settings[self::SETTINGS_KEY] = $current;
        $org->module_settings = $settings;
        $org->save();

        return self::resolve($editId !== '' ? $editId : null);
    }

    /** @return list<array<string, mixed>> */
    public static function listComposeTemplates(): array
    {
        $stored = self::rawStored();
        $templates = $stored['compose_templates'] ?? [];
        if (! is_array($templates)) {
            return [];
        }

        return array_values(array_filter(array_map(function ($row) {
            if (! is_array($row)) {
                return null;
            }

            return [
                'id' => (string) ($row['id'] ?? ''),
                'name' => (string) ($row['name'] ?? 'Untitled'),
                'subject' => (string) ($row['subject'] ?? ''),
                'body' => (string) ($row['body'] ?? ''),
                'created_at' => $row['created_at'] ?? null,
                'updated_at' => $row['updated_at'] ?? null,
            ];
        }, $templates)));
    }

    /**
     * @param  array{name: string, subject: string, body: string, id?: string}  $data
     * @return list<array<string, mixed>>
     */
    public static function saveComposeTemplate(array $data): array
    {
        $org = self::platformOrganization();
        if (! $org) {
            abort(422, 'PLATFORM organization not found.');
        }

        $name = trim((string) ($data['name'] ?? ''));
        $subject = trim((string) ($data['subject'] ?? ''));
        $body = (string) ($data['body'] ?? '');
        if ($name === '') {
            abort(422, 'Enter a template name.');
        }
        if ($subject === '' && trim($body) === '') {
            abort(422, 'Template needs a subject or body.');
        }

        $settings = $org->module_settings ?? [];
        $current = is_array($settings[self::SETTINGS_KEY] ?? null) ? $settings[self::SETTINGS_KEY] : [];
        $templates = is_array($current['compose_templates'] ?? null) ? $current['compose_templates'] : [];
        $id = trim((string) ($data['id'] ?? ''));
        $now = now()->toIso8601String();

        if ($id !== '') {
            $found = false;
            foreach ($templates as $i => $row) {
                if (! is_array($row) || (string) ($row['id'] ?? '') !== $id) {
                    continue;
                }
                $templates[$i] = array_merge($row, [
                    'name' => $name,
                    'subject' => $subject,
                    'body' => $body,
                    'updated_at' => $now,
                ]);
                $found = true;
                break;
            }
            if (! $found) {
                abort(404, 'Email template not found.');
            }
        } else {
            $templates[] = [
                'id' => (string) Str::uuid(),
                'name' => $name,
                'subject' => $subject,
                'body' => $body,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        usort($templates, fn ($a, $b) => strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
        $current['compose_templates'] = array_values($templates);
        $settings[self::SETTINGS_KEY] = $current;
        $org->module_settings = $settings;
        $org->save();

        return self::listComposeTemplates();
    }

    /** @return list<array<string, mixed>> */
    public static function deleteComposeTemplate(string $id): array
    {
        $org = self::platformOrganization();
        if (! $org) {
            abort(422, 'PLATFORM organization not found.');
        }

        $settings = $org->module_settings ?? [];
        $current = is_array($settings[self::SETTINGS_KEY] ?? null) ? $settings[self::SETTINGS_KEY] : [];
        $templates = is_array($current['compose_templates'] ?? null) ? $current['compose_templates'] : [];
        $before = count($templates);
        $templates = array_values(array_filter(
            $templates,
            fn ($row) => ! is_array($row) || (string) ($row['id'] ?? '') !== $id
        ));
        if (count($templates) === $before) {
            abort(404, 'Email template not found.');
        }

        $current['compose_templates'] = $templates;
        $settings[self::SETTINGS_KEY] = $current;
        $org->module_settings = $settings;
        $org->save();

        return self::listComposeTemplates();
    }

    /**
     * @param  'default'|'auth'  $profile
     */
    public static function applyMailConfig(string $profile = 'default', ?string $accountId = null): void
    {
        $stored = self::ensureAccounts(self::rawStored());
        $defaults = self::accountDefaults();

        if ($profile === 'auth' && ! empty($stored['auth_smtp_host'])) {
            $host = (string) $stored['auth_smtp_host'];
            $port = (int) ($stored['auth_smtp_port'] ?? 587);
            $encryption = (string) ($stored['auth_smtp_encryption'] ?? 'tls');
            $username = (string) ($stored['auth_smtp_username'] ?? '');
            $password = $stored['auth_smtp_password'] ?? null;
            $fromAddress = trim((string) ($stored['auth_from_address'] ?? ''))
                ?: trim((string) ($stored['auth_smtp_username'] ?? ''))
                ?: (string) ($stored['from_address'] ?? $defaults['from_address']);
            $fromName = trim((string) ($stored['auth_from_name'] ?? ''))
                ?: (string) ($stored['from_name'] ?? $defaults['from_name']);
            if ($username === '') {
                $username = $fromAddress;
            }
        } else {
            $account = self::findAccount($stored, $accountId) ?? $defaults;
            $host = (string) ($account['smtp_host'] ?? '');
            $port = (int) ($account['smtp_port'] ?? 587);
            $encryption = (string) ($account['smtp_encryption'] ?? 'tls');
            $username = (string) ($account['smtp_username'] ?? '');
            $password = $account['smtp_password'] ?? null;
            $fromAddress = (string) ($account['from_address'] ?? '');
            $fromName = (string) ($account['from_name'] ?? '');
        }

        if ($host === '') {
            return;
        }

        $useSmtps = $port === 465 || $encryption === 'ssl';

        Config::set('mail.default', 'smtp');
        Config::set('mail.mailers.smtp', [
            'transport' => 'smtp',
            'scheme' => $useSmtps ? 'smtps' : null,
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption === 'none' ? null : ($useSmtps ? 'ssl' : $encryption),
            'username' => $username !== '' ? $username : null,
            'password' => $password,
            'timeout' => 20,
        ]);

        $effectiveFrom = trim($fromAddress);
        if ($effectiveFrom === '' || ! str_contains($effectiveFrom, '@')) {
            $effectiveFrom = trim($username);
        }
        if ($effectiveFrom === '' || ! str_contains($effectiveFrom, '@')) {
            $effectiveFrom = trim((string) Config::get('mail.from.address', ''));
        }

        Config::set('mail.from', [
            'address' => $effectiveFrom,
            'name' => $fromName !== '' ? $fromName : 'Centrix',
        ]);

        // Rebuild the smtp mailer so alwaysFrom matches the account we just applied.
        // Config::set alone does not update a previously resolved Mailer instance.
        Mail::purge('smtp');
        if ($effectiveFrom !== '' && str_contains($effectiveFrom, '@')) {
            Mail::mailer('smtp')->alwaysFrom(
                $effectiveFrom,
                $fromName !== '' ? $fromName : 'Centrix',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function sendRaw(string $to, string $subject, string $body, ?User $user = null, array $meta = []): PlatformMailMessage
    {
        return app(PlatformMailboxService::class)->send($to, $subject, $body, $user, $meta);
    }
}
