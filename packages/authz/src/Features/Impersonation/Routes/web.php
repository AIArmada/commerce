<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Impersonation\EntryPoints\Http\LeaveImpersonationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])
    ->prefix('authz')
    ->name('authz.')
    ->group(function (): void {
        Route::post('leave-impersonation', LeaveImpersonationController::class)->name('leave-impersonation');
    });
