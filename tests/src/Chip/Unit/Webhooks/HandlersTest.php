<?php

declare(strict_types=1);

use AIArmada\Chip\Data\EnrichedWebhookPayload;
use AIArmada\Chip\Data\WebhookResult;
use AIArmada\Chip\Webhooks\Handlers\PaymentFailedHandler;
use AIArmada\Chip\Webhooks\Handlers\PurchaseCancelledHandler;
use AIArmada\Chip\Webhooks\Handlers\PurchasePaidHandler;
use AIArmada\Chip\Webhooks\Handlers\PurchaseRefundedHandler;
use AIArmada\Chip\Webhooks\Handlers\WebhookHandler;

it('skips webhook events without a local purchase', function (string $handlerClass, string $event): void {
    assert(is_subclass_of($handlerClass, WebhookHandler::class));
    $handler = app($handlerClass);

    foreach ([[], ['id' => '01920000-0000-7000-8000-000000000827']] as $rawPayload) {
        $result = $handler->handle(new EnrichedWebhookPayload(
            event: $event,
            rawPayload: $rawPayload,
            localPurchaseId: null,
        ));

        expect($result)->toBeInstanceOf(WebhookResult::class)
            ->and($result->isSkipped())->toBeTrue()
            ->and($result->message)->toContain('not found');
    }
})->with([
    [PurchasePaidHandler::class, 'purchase.paid'],
    [PurchaseCancelledHandler::class, 'purchase.cancelled'],
    [PurchaseRefundedHandler::class, 'payment.refunded'],
    [PaymentFailedHandler::class, 'purchase.payment_failure'],
]);
