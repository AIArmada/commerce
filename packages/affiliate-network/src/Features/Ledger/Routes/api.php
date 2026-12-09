<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Http\Controllers\AdjustNetworkConversionController;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Http\Controllers\ReportNetworkConversionController;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Http\Controllers\VoidNetworkConversionController;
use Illuminate\Support\Facades\Route;

if (config('affiliate-network.postbacks.enabled', false)) {
    Route::middleware((array) config('affiliate-network.postbacks.middleware', ['api', 'throttle:60,1']))
        ->prefix((string) config('affiliate-network.postbacks.prefix', 'api/affiliate-network'))
        ->name('affiliate-network.conversions.')
        ->group(function (): void {
            Route::post('/conversions', ReportNetworkConversionController::class)->name('report');
            Route::post('/conversions/void', VoidNetworkConversionController::class)->name('void');
            Route::post('/conversions/adjust', AdjustNetworkConversionController::class)->name('adjust');
        });
}
