<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Reporting\EntryPoints\Http\ReportExportController;
use Illuminate\Support\Facades\Route;

Route::middleware([...config('signals.http.middleware', ['api']), 'auth', 'throttle:60,1'])
    ->prefix(config('signals.http.prefix', 'api/signals'))
    ->group(function (): void {
        Route::post('/analytics/exports', [ReportExportController::class, 'create'])->name('signals.analytics.exports.create');
        Route::get('/analytics/exports/{export}', [ReportExportController::class, 'status'])->whereUuid('export')->name('signals.analytics.exports.status');
        Route::get('/analytics/exports/{export}/download', [ReportExportController::class, 'download'])->whereUuid('export')->name('signals.analytics.exports.download');
    });
