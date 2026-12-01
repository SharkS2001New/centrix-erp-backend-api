<?php

namespace Tests\Unit;

use App\Services\SystemIssues\SystemIssueAlertSettingsResolver;
use Tests\TestCase;

class SystemIssueAlertSettingsResolverTest extends TestCase
{
    public function test_normalizes_and_deduplicates_multiple_digest_addresses(): void
    {
        $settings = SystemIssueAlertSettingsResolver::normalize([
            'digest_emails' => ['Ops@example.com', 'admin@example.com', 'ops@example.com'],
        ]);

        $this->assertSame(['ops@example.com', 'admin@example.com'], $settings['digest_emails']);
        $this->assertSame('ops@example.com', $settings['digest_email']);
    }

    public function test_reads_existing_single_address_settings_as_a_recipient_list(): void
    {
        $settings = SystemIssueAlertSettingsResolver::normalize([
            'digest_email' => 'ops@example.com',
        ]);

        $this->assertSame(['ops@example.com'], $settings['digest_emails']);
        $this->assertSame('ops@example.com', $settings['digest_email']);
    }
}
