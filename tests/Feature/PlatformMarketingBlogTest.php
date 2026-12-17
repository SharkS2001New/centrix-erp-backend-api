<?php

namespace Tests\Feature;

use App\Models\PlatformMarketingBlog;
use App\Models\User;
use App\Services\Platform\MarketingBlogHtml;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class PlatformMarketingBlogTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_blogs_permission_is_independent_and_legacy_billing_access_is_preserved(): void
    {
        config(['erp.platform_require_two_factor' => false]);
        $admin = User::where('username', 'superadmin')->firstOrFail();
        $admin->forceFill([
            'platform_permissions' => [\App\Services\Platform\PlatformAdminPermissions::BLOGS],
        ])->save();
        Sanctum::actingAs($admin->fresh());

        $this->getJson('/api/v1/admin/marketing-blogs')->assertOk();
        $this->getJson('/api/v1/admin/platform-plans')
            ->assertForbidden()
            ->assertJsonPath('required_permission', 'billing');

        $admin->forceFill([
            'platform_permissions' => [\App\Services\Platform\PlatformAdminPermissions::BILLING],
        ])->save();
        Sanctum::actingAs($admin->fresh());
        $this->getJson('/api/v1/admin/marketing-blogs')->assertOk();
    }

    public function test_html_sanitizer_strips_scripts_and_keeps_images(): void
    {
        $html = '<p>Hello</p><script>alert(1)</script><img src="https://example.com/a.jpg" alt="x" onerror="alert(1)"><a href="javascript:alert(1)">bad</a>';
        $clean = MarketingBlogHtml::sanitize($html);
        $this->assertStringContainsString('<p>Hello</p>', $clean);
        $this->assertStringContainsString('<img', $clean);
        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
    }

    public function test_html_sanitizer_preserves_word_tables_and_safe_formatting(): void
    {
        $clean = MarketingBlogHtml::sanitize(
            '<h2 style="font-size:20pt;color:#185fa5">Prices</h2>'
            .'<table><thead><tr><th style="background-color:#f2f2f2">Package</th><th>Price</th></tr></thead>'
            .'<tbody><tr><td>Starter</td><td>KES 1,500</td></tr></tbody></table>',
        );

        $this->assertStringContainsString('<h2 style="font-size: 20pt; color: #185fa5">Prices</h2>', $clean);
        $this->assertStringContainsString('<table>', $clean);
        $this->assertStringContainsString('<thead>', $clean);
        $this->assertStringContainsString('<th style="background-color: #f2f2f2">Package</th>', $clean);
        $this->assertStringContainsString('KES 1,500', $clean);
    }

    public function test_super_admin_can_publish_html_blog_with_image_upload(): void
    {
        Storage::fake('public');
        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $upload = $this->post('/api/v1/admin/marketing-blogs/upload-image', [
            'image' => UploadedFile::fake()->image('cover.jpg', 1600, 900),
        ]);
        $upload->assertCreated();
        $url = $upload->json('url');
        $path = $upload->json('path');
        $this->assertNotEmpty($url);
        $this->assertNotEmpty($path);
        // Must land on the public disk (local or R2), not only storage_path('app/public').
        $this->assertTrue(
            Storage::disk('public')->exists($path),
            'Uploaded blog image missing from public disk at '.$path,
        );

        $create = $this->postJson('/api/v1/admin/marketing-blogs', [
            'title' => 'Debtors guide',
            'excerpt' => 'How debtors work',
            'body' => '<p>Track balances.</p><img src="'.$url.'" alt="cover">',
            'cover_image_url' => $url,
            'category' => 'guides',
        ]);
        $create->assertCreated();
        $id = $create->json('data.id');

        $this->postJson("/api/v1/admin/marketing-blogs/{$id}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        $slug = $create->json('data.slug');
        $public = $this->getJson('/api/v1/public/marketing-blogs/'.$slug);
        $public->assertOk()
            ->assertJsonPath('data.title', 'Debtors guide')
            ->assertJsonPath('data.body_is_html', true);

        $this->assertTrue(
            PlatformMarketingBlog::query()->where('slug', $slug)->firstOrFail()->isPublished()
        );
    }

    public function test_draft_title_change_updates_slug(): void
    {
        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $create = $this->postJson('/api/v1/admin/marketing-blogs', [
            'title' => 'First title',
            'body' => 'Plain body text',
        ])->assertCreated();

        $id = $create->json('data.id');
        $this->patchJson("/api/v1/admin/marketing-blogs/{$id}", [
            'title' => 'Second title',
        ])->assertOk()
            ->assertJsonPath('data.slug', 'second-title');
    }

    public function test_public_blog_view_tracking_increments_published_post_and_admin_lists_count(): void
    {
        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $create = $this->postJson('/api/v1/admin/marketing-blogs', [
            'title' => 'Views guide',
            'body' => '<p>Track article views.</p>',
        ])->assertCreated();
        $id = $create->json('data.id');
        $slug = $create->json('data.slug');

        $this->postJson("/api/v1/admin/marketing-blogs/{$id}/publish")->assertOk();
        $this->postJson("/api/v1/public/marketing-blogs/{$slug}/view")
            ->assertOk()
            ->assertJsonPath('recorded', true)
            ->assertJsonPath('view_count', 1);
        $this->getJson("/api/v1/public/marketing-blogs/{$slug}")
            ->assertOk()
            ->assertJsonPath('data.view_count', 1);

        $this->assertSame(
            1,
            PlatformMarketingBlog::query()->findOrFail($id)->view_count,
        );
        $this->getJson('/api/v1/admin/marketing-blogs')
            ->assertOk()
            ->assertJsonPath('data.0.view_count', 1);
    }

    public function test_public_blog_view_tracking_does_not_count_drafts(): void
    {
        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $create = $this->postJson('/api/v1/admin/marketing-blogs', [
            'title' => 'Draft guide',
            'body' => '<p>Not published.</p>',
        ])->assertCreated();
        $id = $create->json('data.id');
        $slug = $create->json('data.slug');

        $this->postJson("/api/v1/public/marketing-blogs/{$slug}/view")->assertNotFound();

        $this->assertSame(
            0,
            PlatformMarketingBlog::query()->findOrFail($id)->view_count,
        );
    }

    public function test_super_admin_can_create_blog_category_and_use_it(): void
    {
        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $createCategory = $this->postJson('/api/v1/admin/marketing-blog-categories', [
            'label' => 'Case studies',
        ]);
        $createCategory->assertCreated()
            ->assertJsonPath('data.label', 'Case studies');
        $slug = $createCategory->json('data.id');
        $this->assertNotEmpty($slug);

        $this->postJson('/api/v1/admin/marketing-blogs', [
            'title' => 'Retail rollout',
            'body' => '<p>A case study.</p>',
            'category' => $slug,
        ])->assertCreated()
            ->assertJsonPath('data.category', $slug);

        $this->getJson('/api/v1/admin/marketing-blog-categories')
            ->assertOk()
            ->assertJsonFragment(['id' => $slug, 'label' => 'Case studies']);
    }
}
