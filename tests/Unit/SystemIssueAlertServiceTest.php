<?php

namespace Tests\Unit;

use App\Models\SystemIssueReport;
use App\Services\SystemIssues\SystemIssueAlertService;
use App\Services\SystemIssues\SystemIssueAlertSettingsResolver;
use App\Services\SystemIssues\SystemIssueFingerprint;
use App\Services\SystemIssues\SystemIssueDigestService;
use App\Services\Platform\PlatformMailSettingsResolver;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class SystemIssueAlertServiceTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_should_send_instant_for_user_report_when_channel_enabled(): void
    {
        $org = SystemIssueAlertSettingsResolver::platformOrganization();
        $this->assertNotNull($org);

        SystemIssueAlertSettingsResolver::save([
            'whatsapp_instant_enabled' => true,
            'whatsapp_number' => '0712345678',
            'instant_email_enabled' => false,
            'email_digest_enabled' => true,
            'digest_email' => 'ops@example.com',
        ]);

        $report = SystemIssueReport::create([
            'organization_id' => $org->id,
            'user_id' => null,
            'kind' => 'user_report',
            'fingerprint' => SystemIssueFingerprint::forReport('user_report', 'UI is slow', '/sales'),
            'status' => 'open',
            'message' => 'UI is slow',
            'reported_by_user' => true,
        ]);

        $service = app(SystemIssueAlertService::class);
        $this->assertTrue($service->shouldSendInstant($report));
    }

    public function test_should_not_send_instant_when_channels_disabled(): void
    {
        SystemIssueAlertSettingsResolver::save([
            'whatsapp_instant_enabled' => false,
            'instant_email_enabled' => false,
            'whatsapp_number' => '0712345678',
            'digest_email' => 'ops@example.com',
        ]);

        $report = new SystemIssueReport([
            'kind' => 'user_report',
            'fingerprint' => 'abc',
            'message' => 'test',
            'reported_by_user' => true,
        ]);

        $this->assertFalse(app(SystemIssueAlertService::class)->shouldSendInstant($report));
    }

    public function test_send_test_email_fails_without_digest_address(): void
    {
        config(['system_issues.digest_email' => '']);
        SystemIssueAlertSettingsResolver::save([
            'digest_emails' => [],
            'instant_email_enabled' => true,
        ]);

        $result = app(SystemIssueAlertService::class)->sendTest(['email']);
        $this->assertFalse($result['ok']);
        $this->assertFalse($result['channels']['email']['ok']);
        $this->assertStringContainsString('digest email addresses', strtolower($result['channels']['email']['message']));
    }

    public function test_digest_sends_separate_messages_to_each_configured_email_address(): void
    {
        Mail::fake();
        $org = SystemIssueAlertSettingsResolver::platformOrganization();
        $this->assertNotNull($org);

        $moduleSettings = $org->module_settings ?? [];
        $moduleSettings[PlatformMailSettingsResolver::SETTINGS_KEY] = array_merge(
            PlatformMailSettingsResolver::defaults(),
            [
                'enabled' => false,
                'accounts' => [],
                'active_account_id' => null,
                'auth_smtp_host' => 'smtp.example.com',
                'auth_smtp_port' => 587,
                'auth_smtp_username' => 'sender@example.com',
                'auth_smtp_password' => 'test-password',
                'auth_smtp_encryption' => 'tls',
                'auth_from_name' => 'Centrix',
                'auth_from_address' => 'sender@example.com',
            ],
        );
        $org->update(['module_settings' => $moduleSettings]);

        SystemIssueAlertSettingsResolver::save([
            'digest_emails' => ['ops@example.com', 'admin@example.com'],
        ]);

        $this->assertTrue(app(SystemIssueDigestService::class)->sendDailyDigest());
        $messages = \App\Models\PlatformMailMessage::query()
            ->where('meta->kind', 'system_issue_digest')
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $messages);
        $this->assertSame(['ops@example.com'], $messages[0]->to_addresses);
        $this->assertSame(['admin@example.com'], $messages[1]->to_addresses);
    }

}
