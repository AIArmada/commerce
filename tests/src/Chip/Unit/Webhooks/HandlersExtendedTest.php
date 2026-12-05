<?php

declare(strict_types=1);

use AIArmada\Chip\Data\EnrichedWebhookPayload;
use AIArmada\Chip\Data\WebhookResult;
use AIArmada\Chip\Webhooks\Handlers\PaymentFailedHandler;
use AIArmada\Chip\Webhooks\Handlers\PurchaseCancelledHandler;
use AIArmada\Chip\Webhooks\Handlers\PurchasePaidHandler;
use AIArmada\Chip\Webhooks\Handlers\PurchaseRefundedHandler;

/**
 * @param  array<string, mixed>  $rawPayload
 */
function createTestEnrichedPayload(string $event, array $rawPayload = []): EnrichedWebhookPayload
{
    $defaultPayload = $event === 'payment.refunded'
        ? [
            'id' => 'payment-' . uniqid(),
            'type' => 'payment',
            'status' => 'refunded',
            'is_test' => true,
            'client_id' => 'client-123',
            'created_on' => time(),
            'updated_on' => time(),
            'payment' => [
                'amount' => 10000,
                'currency' => 'MYR',
                'net_amount' => 10000,
                'fee_amount' => 0,
                'pending_amount' => 0,
                'payment_type' => 'refund',
                'is_outgoing' => true,
            ],
            'related_to' => [
                'type' => 'purchase',
                'id' => '01920000-0000-7000-8000-000000000827',
            ],
        ]
        : [
            'id' => 'purchase-' . uniqid(),
            'type' => 'purchase',
            'status' => 'paid',
            'is_test' => true,
            'client_id' => 'client-123',
            'created_on' => time(),
            'updated_on' => time(),
        ];

    $payload = array_merge($defaultPayload, $rawPayload);

    return new EnrichedWebhookPayload(
        event: $event,
        rawPayload: $payload,
        localPurchaseId: null,
        owner: null,
        receivedAt: now(),
        purchaseId: data_get($payload, 'related_to.id') ?? ($payload['id'] ?? '01920000-0000-7000-8000-000000000827'),
        clientId: $payload['client_id'] ?? 'client-123',
    );
}

describe('Handler edge cases', function (): void {
    it('all handlers handle empty payload gracefully', function (): void {
        $handlers = [
            app(PurchasePaidHandler::class),
            app(PurchaseCancelledHandler::class),
            app(PaymentFailedHandler::class),
            app(PurchaseRefundedHandler::class),
        ];

        $events = [
            'purchase.paid',
            'purchase.cancelled',
            'purchase.payment_failure',
            'payment.refunded',
        ];

        foreach ($handlers as $index => $handler) {
            $payload = createTestEnrichedPayload($events[$index], []);
            $result = $handler->handle($payload);

            expect($result)->toBeInstanceOf(WebhookResult::class);
        }
    });
});
