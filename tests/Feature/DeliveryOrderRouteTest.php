<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\Operations\DeliveryOrderController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class DeliveryOrderRouteTest extends TestCase
{
    public function test_delivery_order_list_route_is_not_captured_by_sale_details(): void
    {
        $route = Route::getRoutes()->match(
            Request::create('/api/v1/sales/delivery-orders', 'GET'),
        );

        $this->assertSame('api/v1/sales/delivery-orders', $route->uri());
        $this->assertSame(DeliveryOrderController::class.'@index', $route->getActionName());
    }
}
