<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Routing\Route;
use Tests\TestCase;

/**
 * Regression: api.orders.stream once pointed at OrderStatusController::stream(), which did not exist, so the
 * route answered 500. Every route must name a controller method that exists.
 */
class RouteIntegrityTest extends TestCase
{
    public function test_every_route_points_at_an_existing_controller_method(): void
    {
        $broken = [];

        /** @var Route $route */
        foreach (app('router')->getRoutes() as $route) {
            $action = $route->getAction('uses');
            if (! is_string($action)) {
                continue; // closures
            }

            [$controller, $method] = str_contains($action, '@') ? explode('@', $action, 2) : [$action, '__invoke'];
            if (! class_exists($controller) || ! method_exists($controller, $method)) {
                $broken[] = $route->uri().' -> '.$action;
            }
        }

        $this->assertSame([], $broken, "Routes pointing at a missing controller method:\n".implode("\n", $broken));
    }
}
