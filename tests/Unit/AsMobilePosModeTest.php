<?php

namespace Tests\Unit;

use App\Services\OrganizationPlatformConfigService;
use PHPUnit\Framework\TestCase;

class AsMobilePosModeTest extends TestCase
{
    public function test_explicit_mode_takes_precedence_over_old_flags(): void
    {
        self::assertSame('modern', OrganizationPlatformConfigService::resolveAsMobilePosMode([
            'as_mobile_pos_mode' => 'modern',
            'as_mobile_legacy_pos_mode' => true,
            'as_mobile_show_order_items_by_line' => true,
        ]));
    }

    public function test_old_settings_are_mapped_to_one_mode(): void
    {
        self::assertSame('legacy', OrganizationPlatformConfigService::resolveAsMobilePosMode([
            'as_mobile_legacy_pos_mode' => true,
            'as_mobile_show_order_items_by_line' => true,
        ]));
        self::assertSame('line_items', OrganizationPlatformConfigService::resolveAsMobilePosMode([]));
        self::assertSame('line_items', OrganizationPlatformConfigService::resolveAsMobilePosMode([
            'as_mobile_show_order_items_by_line' => false,
        ]));
    }
}
