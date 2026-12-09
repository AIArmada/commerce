<?php

declare(strict_types=1);

use AIArmada\Affiliates\EntryPoints\Http\Middleware\EnsureApiAuthorized;
use AIArmada\Affiliates\Features\Identity\EntryPoints\Http\AffiliateApiController;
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
            Route::get('{code}/summary', [AffiliateApiController::class, 'summary'])->name('summary');
            Route::post('{code}/links', [AffiliateApiController::class, 'links'])->name('links');
            Route::get('{code}/creatives', [AffiliateApiController::class, 'creatives'])->name('creatives');
        });
    });
