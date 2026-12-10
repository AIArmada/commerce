<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Impersonation;

use AIArmada\Authz\Features\Impersonation\Actions\ImpersonateManager;
use AIArmada\Authz\Features\Impersonation\Api\ImpersonationApi;
use AIArmada\Authz\Features\Impersonation\EntryPoints\Http\LeaveImpersonationController;
use Illuminate\Contracts\Foundation\Application;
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

        Route::post('authz/leave-impersonation', LeaveImpersonationController::class)
            ->middleware(['web', 'auth'])
            ->name('authz.leave-impersonation');
    }
}
