<?php

namespace Tests\Feature;

use App\Modules\Payments\Http\Controllers\TenantLeaseController;
use App\Modules\Portfolio\Http\Controllers\LandlordContextController;
use App\Modules\Tenancy\Http\Controllers\MyHomesController;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class RouteInventoryTest extends TestCase
{
    /** Modules whose controllers must sit behind the landlord stack unless listed in OUTSIDE_LANDLORD_CONTEXT. */
    private const MODULE_PREFIXES = ['App\\Modules\\Portfolio\\', 'App\\Modules\\Tenancy\\', 'App\\Modules\\Billing\\', 'App\\Modules\\Payments\\'];

    /**
     * Portfolio/Tenancy controllers that deliberately run outside landlord.context, with the role gate they need.
     *
     * @var array<class-string, string>
     */
    private const OUTSIDE_LANDLORD_CONTEXT = [
        LandlordContextController::class => 'active.role:manager',
        MyHomesController::class => 'active.role:tenant',
        TenantLeaseController::class => 'active.role:tenant',
    ];

    public function test_landlord_module_routes_carry_the_full_middleware_stack(): void
    {
        $checked = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var RoutingRoute $route */
            $controller = $route->getControllerClass();

            if ($controller === null || ! Str::startsWith($controller, self::MODULE_PREFIXES)) {
                continue;
            }

            $middleware = $route->gatherMiddleware();
            $label = $route->methods()[0].' /'.$route->uri();

            foreach (['auth', 'phone.verified'] as $required) {
                $this->assertContains($required, $middleware, "{$label} is missing {$required}");
            }

            if (array_key_exists($controller, self::OUTSIDE_LANDLORD_CONTEXT)) {
                $this->assertContains(self::OUTSIDE_LANDLORD_CONTEXT[$controller], $middleware, "{$label} has the wrong role gate");
                $this->assertNotContains('landlord.context', $middleware, "{$label} must not resolve a landlord");
            } else {
                $this->assertContains('active.role:landlord,manager', $middleware, "{$label} is missing active.role:landlord,manager");
                $this->assertContains('landlord.context', $middleware, "{$label} is missing landlord.context");
            }

            $checked++;
        }

        $this->assertGreaterThan(0, $checked);
    }

    public function test_phase_2b_routes_exist_with_their_guards(): void
    {
        $landlordStack = ['auth', 'phone.verified', 'active.role:landlord,manager', 'landlord.context'];
        $expected = [
            'managers.index' => $landlordStack,
            'managers.create' => $landlordStack,
            'managers.store' => [...$landlordStack, 'throttle:10,1'],
            'managers.edit' => $landlordStack,
            'managers.update' => $landlordStack,
            'managers.destroy' => $landlordStack,
            'manager-invites.resend' => [...$landlordStack, 'throttle:10,1'],
            'manager-invites.destroy' => $landlordStack,
            'tenants.invite.store' => ['landlord.context', 'throttle:10,1'],
            'tenants.invite.destroy' => ['landlord.context'],
            'landlord-context.edit' => ['auth', 'phone.verified', 'active.role:manager'],
            'landlord-context.update' => ['auth', 'phone.verified', 'active.role:manager'],
            'tenant.homes' => ['auth', 'phone.verified', 'active.role:tenant'],
            'invites.show' => ['throttle:30,1'],
            'invites.accept' => ['auth', 'phone.verified', 'throttle:10,1'],
            'invites.logout' => ['auth', 'throttle:10,1'],
            'invites.register' => ['guest', 'throttle:30,1'],
            'invites.register.store' => ['guest', 'throttle:6,1'],
        ];

        foreach ($expected as $name => $middleware) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "Route [{$name}] is missing");

            foreach ($middleware as $required) {
                $this->assertContains($required, $route->gatherMiddleware(), "{$name} is missing {$required}");
            }
        }

        $this->assertNotContains('auth', Route::getRoutes()->getByName('invites.show')?->gatherMiddleware() ?? []);

        foreach (['tenant.homes', 'landlord-context.edit', 'landlord-context.update'] as $name) {
            $this->assertNotContains('landlord.context', Route::getRoutes()->getByName($name)?->gatherMiddleware() ?? [], "{$name} must not resolve a landlord");
        }
    }

    public function test_phase_3a_routes_exist_with_their_guards(): void
    {
        $landlordStack = ['auth', 'phone.verified', 'active.role:landlord,manager', 'landlord.context'];
        $expected = [
            'charge-templates.store' => $landlordStack,
            'charge-templates.update' => $landlordStack,
            'charge-templates.destroy' => $landlordStack,
            'invoices.store' => $landlordStack,
            'invoices.mark-void' => $landlordStack,
            'payments.store' => [...$landlordStack, 'throttle:30,1'],
            'payments.reverse' => $landlordStack,
            'payments.index' => $landlordStack,
            'payments.csv' => $landlordStack,
            'payments.proof' => $landlordStack,
            'leases.show' => $landlordStack,
            'leases.cancel' => $landlordStack,
            'tenant.leases.show' => ['auth', 'phone.verified', 'active.role:tenant'],
        ];

        foreach ($expected as $name => $middleware) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "Route [{$name}] is missing");

            foreach ($middleware as $required) {
                $this->assertContains($required, $route->gatherMiddleware(), "{$name} is missing {$required}");
            }
        }
    }

    public function test_phase_3b_routes_exist_with_their_guards(): void
    {
        $landlordStack = ['auth', 'phone.verified', 'active.role:landlord,manager', 'landlord.context'];

        foreach (['leases.late-fee.update' => 'PUT', 'invoice-lines.waive' => 'POST'] as $name => $method) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "Route [{$name}] is missing");
            $this->assertContains($method, $route->methods(), "{$name} should accept {$method}");

            foreach ($landlordStack as $required) {
                $this->assertContains($required, $route->gatherMiddleware(), "{$name} is missing {$required}");
            }
        }
    }
}
