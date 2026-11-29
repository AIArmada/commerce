<?php

declare(strict_types=1);

use AIArmada\Docs\Features\Delivery\EntryPoints\Http\Controllers\DocShareController;
use AIArmada\Docs\Features\Delivery\EntryPoints\Http\Controllers\DocTrackingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'throttle:60,1,docs-track'])->prefix('docs/track')->group(function (): void {
    Route::get('/open/{token}', [DocTrackingController::class, 'open'])->name('docs.track.open');
    Route::get('/click/{token}', [DocTrackingController::class, 'click'])->name('docs.track.click');
});

Route::middleware(['web', 'throttle:60,1,docs-share-show'])->prefix('docs/share')->group(function (): void {
    Route::get('/{token}', [DocShareController::class, 'show'])->name('docs.share.show');
});

Route::middleware(['web', 'throttle:10,1,docs-share-pdf'])->prefix('docs/share')->group(function (): void {
    Route::get('/{token}/pdf', [DocShareController::class, 'pdf'])->name('docs.share.pdf');
});
