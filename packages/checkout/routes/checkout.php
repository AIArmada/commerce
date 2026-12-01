<?php

declare(strict_types=1);

use AIArmada\Checkout\EntryPoints\Http\Controllers\CheckoutWebhookController;
use AIArmada\Checkout\EntryPoints\Http\Controllers\PaymentCallbackController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;

Route::prefix(config('checkout.routes.prefix', 'checkout'))
    ->middleware(config('checkout.routes.middleware', ['web']))
    ->group(function (): void {
        foreach (config('checkout.routes.callbacks', []) as $type => $gatewayRoutes) {
            if (! is_array($gatewayRoutes)) {
                continue;
            }

            foreach ($gatewayRoutes as $gateway => $path) {
                if (! is_string($path) || $path === '') {
                    continue;
                }

                Route::match(['GET', 'POST'], $path, [PaymentCallbackController::class, $type])
                    ->withoutMiddleware([VerifyCsrfToken::class, ValidateCsrfToken::class])
                    ->name("checkout.payment.{$gateway}.{$type}");
            }
        }

        Route::match(['GET', 'POST'], 'payment/{gateway}/success', [PaymentCallbackController::class, 'success'])
            ->withoutMiddleware([VerifyCsrfToken::class, ValidateCsrfToken::class])
            ->where('gateway', '[A-Za-z0-9_-]+')
            ->name('checkout.payment.gateway.success');

        Route::match(['GET', 'POST'], 'payment/{gateway}/failure', [PaymentCallbackController::class, 'failure'])
            ->withoutMiddleware([VerifyCsrfToken::class, ValidateCsrfToken::class])
            ->where('gateway', '[A-Za-z0-9_-]+')
            ->name('checkout.payment.gateway.failure');

        Route::match(['GET', 'POST'], 'payment/{gateway}/cancel', [PaymentCallbackController::class, 'cancel'])
            ->withoutMiddleware([VerifyCsrfToken::class, ValidateCsrfToken::class])
            ->where('gateway', '[A-Za-z0-9_-]+')
            ->name('checkout.payment.gateway.cancel');
    });

Route::prefix(config('checkout.routes.webhook_prefix', 'webhooks'))
    ->middleware(config('checkout.routes.webhook_middleware', ['api']))
    ->group(function (): void {
        foreach (config('checkout.routes.webhooks', []) as $webhook) {
            if (! is_array($webhook)) {
                continue;
            }

            $path = $webhook['path'] ?? null;
            $name = $webhook['config'] ?? null;

            if (! is_string($path) || $path === '' || ! is_string($name) || $name === '') {
                continue;
            }

            Route::post($path, CheckoutWebhookController::class)->name($name);
        }

        Route::post('{gateway}', CheckoutWebhookController::class)
            ->where('gateway', '[A-Za-z0-9_-]+')
            ->name('checkout.webhook.gateway');
    });
