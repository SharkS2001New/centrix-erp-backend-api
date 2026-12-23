<?php

namespace Tests\Unit;

use App\Services\Notifications\NotificationWorkspaceMatcher;
use Tests\TestCase;

class NotificationWorkspaceMatcherTest extends TestCase
{
    private NotificationWorkspaceMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = app(NotificationWorkspaceMatcher::class);
    }

    public function test_fulfillment_trip_notification_does_not_belong_to_backoffice(): void
    {
        $item = [
            'action_url' => '/fulfillment/trips/42',
            'action_request' => [
                'type' => 'trip_activity',
                'module' => 'inventory',
            ],
        ];

        $this->assertFalse($this->matcher->belongsToWorkspace($item, 'backoffice'));
        $this->assertTrue($this->matcher->belongsToWorkspace($item, 'distribution'));
    }

    public function test_stock_transfer_approval_stays_in_backoffice(): void
    {
        $item = [
            'action_url' => '/inventory/transfers/1',
            'action_request' => [
                'type' => 'stock_transfer',
                'module' => 'inventory',
            ],
        ];

        $this->assertTrue($this->matcher->belongsToWorkspace($item, 'backoffice'));
    }

    public function test_unscoped_notice_belongs_to_backoffice_only(): void
    {
        $item = [
            'action_url' => null,
            'type' => 'info',
        ];

        $this->assertTrue($this->matcher->belongsToWorkspace($item, 'backoffice'));
        $this->assertFalse($this->matcher->belongsToWorkspace($item, 'distribution'));
    }

    public function test_backoffice_fulfillment_routes_prefix_stays_in_backoffice(): void
    {
        $item = [
            'action_url' => '/fulfillment/routes/plan',
            'action_request' => [
                'module' => 'inventory',
            ],
        ];

        $this->assertTrue($this->matcher->belongsToWorkspace($item, 'backoffice'));
        $this->assertFalse($this->matcher->belongsToWorkspace($item, 'distribution'));
    }

    public function test_inventory_expiry_alert_belongs_to_backoffice(): void
    {
        $item = [
            'type' => 'alert',
            'title' => 'Inventory expiry alert',
            'action_url' => '/inventory/expiring',
        ];

        $this->assertTrue($this->matcher->belongsToWorkspace($item, 'backoffice'));
        $this->assertTrue($this->matcher->belongsToWorkspace($item, 'hospitality_backoffice'));
        $this->assertFalse($this->matcher->belongsToWorkspace($item, 'pos'));
    }

    public function test_pos_catalog_pricing_does_not_belong_to_backoffice(): void
    {
        $item = [
            'type' => 'catalog_pricing',
            'title' => 'Price updated',
            'action_url' => '/pos',
        ];

        $this->assertTrue($this->matcher->belongsToWorkspace($item, 'pos'));
        $this->assertFalse($this->matcher->belongsToWorkspace($item, 'backoffice'));
    }
}