<?php

declare(strict_types=1);

use AIArmada\Chip\Features\Collect\Actions\PurchasesApi;
use AIArmada\Chip\Features\Collect\Api\PurchaseOperations;
use AIArmada\Chip\Features\Collect\FeatureServiceProvider as CollectServiceProvider;
use AIArmada\Chip\Features\Payouts\FeatureServiceProvider as PayoutsServiceProvider;
use AIArmada\Chip\Features\Statements\FeatureServiceProvider as StatementsServiceProvider;
use AIArmada\Chip\Features\WebhookDelivery\FeatureServiceProvider as WebhookDeliveryServiceProvider;

it('registers native CHIP feature providers and preserves declared resource ownership', function (): void {
    $root = dirname(__DIR__, 4) . '/packages/chip/src/Features';
    $collect = json_decode((string) file_get_contents($root . '/Collect/feature.json'), true, 512, JSON_THROW_ON_ERROR);
    $payouts = json_decode((string) file_get_contents($root . '/Payouts/feature.json'), true, 512, JSON_THROW_ON_ERROR);

    expect(app()->getProvider(CollectServiceProvider::class))->toBeInstanceOf(CollectServiceProvider::class)
        ->and(app()->getProvider(PayoutsServiceProvider::class))->toBeInstanceOf(PayoutsServiceProvider::class)
        ->and(app()->getProvider(StatementsServiceProvider::class))->toBeInstanceOf(StatementsServiceProvider::class)
        ->and(app()->getProvider(WebhookDeliveryServiceProvider::class))->toBeInstanceOf(WebhookDeliveryServiceProvider::class)
        ->and(app()->make(PurchaseOperations::class))->toBeInstanceOf(PurchasesApi::class)
        ->and($payouts['owns'])->toContain('table:chip_send_instructions')
        ->and($collect['owns'])->toContain('table:chip_purchases', 'table:chip_clients', 'table:chip_payments', 'store:chip.purchase_cache');
});
