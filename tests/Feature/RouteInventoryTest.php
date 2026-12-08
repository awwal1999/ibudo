<?php

namespace Tests\Feature;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RouteInventoryTest extends TestCase
{
    public function test_landlord_module_routes_carry_the_full_middleware_stack(): void
    {
        $checked = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var RoutingRoute $route */
            $controller = $route->getControllerClass();

            if ($controller === null || ! str_starts_with($controller, 'App\\Modules\\Portfolio\\') && ! str_starts_with($controller, 'App\\Modules\\Tenancy\\')) {
                continue;
            }

            $middleware = $route->gatherMiddleware();
            $label = $route->methods()[0].' /'.$route->uri();

            foreach (['auth', 'phone.verified', 'landlord.context'] as $required) {
                $this->assertContains($required, $middleware, "{$label} is missing {$required}");
            }
            $this->assertNotEmpty(
                array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'active.role:')),
                "{$label} is missing active.role:",
            );
            $checked++;
        }

        $this->assertGreaterThan(0, $checked);
    }
}
