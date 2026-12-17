<?php

namespace Tests\Unit;

use App\Services\Platform\PlatformAdminPermissions;
use PHPUnit\Framework\TestCase;

class PlatformAdminPermissionsTest extends TestCase
{
    public function test_platform_blogs_is_a_separately_assignable_area(): void
    {
        $this->assertContains(PlatformAdminPermissions::BLOGS, PlatformAdminPermissions::codes());
        $this->assertSame(
            [PlatformAdminPermissions::BLOGS],
            PlatformAdminPermissions::normalizeForStorage([PlatformAdminPermissions::BLOGS]),
        );
        $this->assertSame(
            PlatformAdminPermissions::BLOGS,
            PlatformAdminPermissions::areaForPath('/api/v1/admin/marketing-blogs'),
        );
        $this->assertSame(
            PlatformAdminPermissions::BLOGS,
            PlatformAdminPermissions::areaForPath('/api/v1/admin/marketing-blog-categories'),
        );
        $this->assertTrue(
            PlatformAdminPermissions::allows(
                [PlatformAdminPermissions::BLOGS],
                PlatformAdminPermissions::BLOGS,
            ),
        );
        $this->assertFalse(
            PlatformAdminPermissions::allows(
                [PlatformAdminPermissions::BLOGS],
                PlatformAdminPermissions::BILLING,
            ),
        );
    }

    public function test_billing_admins_keep_legacy_access_to_platform_blogs(): void
    {
        $this->assertTrue(
            PlatformAdminPermissions::allows(
                [PlatformAdminPermissions::BILLING],
                PlatformAdminPermissions::BLOGS,
            ),
        );
    }
}
