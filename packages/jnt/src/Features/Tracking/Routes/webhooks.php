<?php

declare(strict_types=1);

use AIArmada\Jnt\Features\Tracking\EntryPoints\Http\WebhookController;
use Illuminate\Support\Facades\Route;

if ((bool) config('jnt.webhooks.enabled', true)) {
    Route::middleware(config('jnt.webhooks.middleware', ['api']))
        ->prefix(config('jnt.webhooks.route', 'webhooks/jnt/status'))
        ->name('jnt.webhooks.')
        ->group(function (): void {
            Route::post('/', [WebhookController::class, 'handle'])->name('status');
        });
}
