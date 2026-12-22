<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Impersonation;

use AIArmada\Authz\Features\Impersonation\Actions\ImpersonateManager;
use AIArmada\Authz\Features\Impersonation\Api\ImpersonationApi;
use AIArmada\Authz\Features\Impersonation\EntryPoints\Http\LeaveImpersonationController;
use AIArmada\Authz\Features\Impersonation\EntryPoints\Http\Middleware\AuthenticateLeaveImpersonation;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->scoped(ImpersonateManager::class);
        $app->scoped(ImpersonationApi::class, static fn (Application $app): ImpersonationApi => $app->make(ImpersonateManager::class));
    }

    public function boot(): void
    {
        $app = $this->app;

        if ($app->routesAreCached()) {
            return;
        }

        $middleware = Arr::wrap(config('authz.impersonate.middleware', ['web', AuthenticateLeaveImpersonation::class]));

        Route::post('authz/leave-impersonation', LeaveImpersonationController::class)
            ->middleware($middleware)
            ->name('authz.leave-impersonation');
    }
}
