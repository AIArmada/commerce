<?php

declare(strict_types=1);

use AIArmada\Affiliates\EntryPoints\Http\Middleware\EnsureApiAuthorized;
use AIArmada\Affiliates\Features\Programs\EntryPoints\Http\ProgramCatalogController;
use AIArmada\Affiliates\Features\Programs\EntryPoints\Http\ProgramMembershipController;
use AIArmada\CommerceSupport\Middleware\NeedsOwner;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Support\Facades\Route;

if (! config('affiliates.api.enabled', false)) {
    return;
}

Route::prefix(config('affiliates.api.prefix', 'api/affiliates'))
    ->middleware(config('affiliates.api.middleware', ['api']))
    ->name('affiliates.api.')
    ->group(function (): void {
        $middleware = [EnsureApiAuthorized::class];

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            $middleware[] = NeedsOwner::class;
        }

        Route::middleware($middleware)->group(function (): void {
            Route::get('programs', [ProgramCatalogController::class, 'index'])->name('programs.index');
            Route::get('programs/{id}/catalog', [ProgramCatalogController::class, 'show'])->name('programs.catalog');
            Route::post('{code}/programs/{id}/join', [ProgramMembershipController::class, 'join'])->name('programs.join');
            Route::get('{code}/programs/{id}/membership', [ProgramMembershipController::class, 'membership'])->name('programs.membership');
        });
    });
