<?php

declare(strict_types=1);

use AIArmada\Jnt\Features\Waybills\EntryPoints\Http\AwbController;
use Illuminate\Support\Facades\Route;

Route::middleware('web')
    ->prefix('jnt/awb')
    ->name('jnt.awb.')
    ->group(function (): void {
        Route::get('{orderId}', [AwbController::class, 'show'])->name('show');
    });
