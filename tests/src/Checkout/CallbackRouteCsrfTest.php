<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;

it('excludes csrf protection from checkout callback routes while keeping unrelated middleware and normal routes protected', function (): void {
    /** @var Router $router */
    $router = app('router');
    $originalWebGroup = $router->getMiddlewareGroups()['web'] ?? [];

    $router->middlewareGroup('web', [
        SubstituteBindings::class,
        PreventRequestForgery::class,
    ]);

    try {
        Route::middleware('web')
            ->post('/_test/csrf-protected-route', static fn (): string => 'ok')
            ->name('test.checkout.csrf-protected');

        $router->getRoutes()->refreshNameLookups();

        foreach ([
            'checkout.payment.chip.success',
            'checkout.payment.gateway.success',
            'checkout.payment.gateway.failure',
            'checkout.payment.gateway.cancel',
        ] as $name) {
            $route = $router->getRoutes()->getByName($name);
            expect($route)->toBeInstanceOf(LaravelRoute::class);

            expect($router->gatherRouteMiddleware($route))
                ->not->toContain(PreventRequestForgery::class)
                ->toContain(SubstituteBindings::class);
        }

        $protectedRoute = $router->getRoutes()->getByName('test.checkout.csrf-protected');
        expect($protectedRoute)->toBeInstanceOf(LaravelRoute::class);

        expect($router->gatherRouteMiddleware($protectedRoute))
            ->toContain(PreventRequestForgery::class)
            ->toContain(SubstituteBindings::class);
    } finally {
        $router->middlewareGroup('web', $originalWebGroup);
    }
});
