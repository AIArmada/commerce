<?php

declare(strict_types=1);

use AIArmada\Chip\EntryPoints\Listeners\StoreWebhookData;
use AIArmada\Chip\Events\WebhookReceived;
use AIArmada\Chip\Features\Collect\Api\PurchaseMirror;

it('does not mirror ignored webhook payloads', function (bool $enabled, string $eventType, array $payload): void {
    config(['chip.webhooks.store_webhooks' => $enabled, 'chip.owner.enabled' => false]);

    $mirror = Mockery::spy(PurchaseMirror::class);

    (new StoreWebhookData($mirror))->handle(new WebhookReceived(eventType: $eventType, payload: $payload));

    $mirror->shouldNotHaveReceived('storePurchasePayload');
    $mirror->shouldNotHaveReceived('storePayment');
})->with([
    'disabled storage' => [false, 'purchase.paid', ['type' => 'purchase', 'id' => 'purch_123']],
    'unrelated payload' => [true, 'payout.success', ['type' => 'payout', 'id' => 'payout_123']],
]);
