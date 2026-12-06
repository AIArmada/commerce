<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Chip\Unit;

use AIArmada\Chip\Support\ResolveWebhookPurchaseId;

it('prefers a related purchase ID over the payment ID', function (): void {
    $payload = [
        'type' => 'payment',
        'related_to' => ['type' => 'purchase', 'id' => 'purchase-123'],
        'id' => 'payment-456',
    ];

    expect(ResolveWebhookPurchaseId::fromPaymentPayload($payload))->toBe('purchase-123')
        ->and(ResolveWebhookPurchaseId::fromAnyPayload($payload))->toBe('purchase-123');
});

it('rejects missing or invalid payment purchase references', function (): void {
    foreach ([
        ['type' => 'purchase', 'id' => 'purchase-123'],
        ['type' => 'payment', 'related_to' => ['type' => 'client', 'id' => 'client-123']],
        ['type' => 'payment', 'related_to' => ['type' => 'purchase', 'id' => '']],
        [],
    ] as $payload) {
        expect(ResolveWebhookPurchaseId::fromPaymentPayload($payload))->toBeNull();
    }
});

it('falls back to purchase payload IDs and handles missing IDs', function (): void {
    expect(ResolveWebhookPurchaseId::fromAnyPayload(['type' => 'purchase', 'id' => 'purchase-789']))->toBe('purchase-789')
        ->and(ResolveWebhookPurchaseId::fromAnyPayload([]))->toBeNull();
});
