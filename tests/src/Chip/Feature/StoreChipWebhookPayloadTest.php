<?php

declare(strict_types=1);

use AIArmada\Chip\Data\EnrichedWebhookPayload;
use AIArmada\Chip\Exceptions\ChipValidationException;
use AIArmada\Chip\Features\Collect\Actions\MarkPurchaseAsPaid;
use AIArmada\Chip\Features\Collect\Actions\StoreChipWebhookPayload;
use AIArmada\Chip\Features\Collect\Api\PurchaseMirror;
use AIArmada\Chip\Features\Collect\Models\Payment;
use AIArmada\Chip\Features\Collect\Models\Purchase;
use AIArmada\Chip\Features\WebhookDelivery\Models\Webhook;
use AIArmada\Chip\Services\ChipCollectService;
use AIArmada\Chip\Testing\WebhookFactory;
use AIArmada\Chip\Webhooks\WebhookRouter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

function storeChipPurchasePayload(array $overrides = []): array
{
    return array_replace_recursive([
        'id' => (string) Str::uuid(),
        'type' => 'purchase',
        'created_on' => 1700000000,
        'updated_on' => 1700000000,
        'brand_id' => '018f0000-0000-7000-8000-000000000170',
        'status' => 'paid',
        'client' => [],
        'purchase' => [
            'currency' => 'MYR',
            'total' => 5000,
        ],
        'transaction_data' => [
            'payment_method' => 'visa',
        ],
        'status_history' => [],
        'platform' => 'api',
        'product' => 'purchases',
        'refund_availability' => 'all',
        'refundable_amount' => 5000,
    ], $overrides);
}

it('rejects purchase resources without an ID before writing', function (): void {
    Log::shouldReceive('warning')->once()->with('CHIP: Purchase resource must contain a type and ID');
    $before = Purchase::query()->withoutOwnerScope()->count();

    (new StoreChipWebhookPayload)->storePurchasePayload(['type' => 'purchase']);

    expect(Purchase::query()->withoutOwnerScope()->count())->toBe($before);
});

it('keeps refunded purchases terminal when a newer ordinary update arrives', function (): void {
    $store = new StoreChipWebhookPayload;
    $id = '018f0000-0000-7000-8000-000000000171';

    $store->storePurchasePayload(storeChipPurchasePayload([
        'id' => $id,
        'status' => 'refunded',
        'updated_on' => 1700000200,
    ]));

    $store->storePurchasePayload(storeChipPurchasePayload([
        'id' => $id,
        'status' => 'paid',
        'updated_on' => 1700000300,
    ]));

    $purchase = Purchase::query()->findOrFail($id);

    expect($purchase->status)->toBe('refunded')
        ->and($purchase->payment_method)->toBe('visa');
});

it('persists the provider payment method and falls back to the payment amount for the total', function (): void {
    $store = new StoreChipWebhookPayload;
    $id = '018f0000-0000-7000-8000-000000000172';

    $payload = storeChipPurchasePayload([
        'id' => $id,
        'purchase' => [
            'currency' => 'MYR',
        ],
        'payment' => [
            'amount' => 3000,
        ],
    ]);

    unset($payload['purchase']['total']);

    $store->storePurchasePayload($payload);

    $purchase = Purchase::query()->findOrFail($id);
    $payment = Payment::query()->where('purchase_id', $id)->first();

    expect($purchase->total_minor)->toBe(3000)
        ->and($purchase->payment_method)->toBe('visa')
        ->and($payment)->not->toBeNull()
        ->and($payment?->currency)->toBe('MYR')
        ->and((int) $payment?->amount)->toBe(3000);
});

it('keeps webhook signatures and transport payloads out of default model serialization', function (): void {
    $webhook = Webhook::forceCreate([
        'title' => 'Serialization webhook',
        'event_type' => 'purchase.paid',
        'events' => ['purchase.paid'],
        'payload' => ['recurring_token' => 'tok_secret'],
        'headers' => ['X-Signature' => 'sig'],
        'signature' => 'sig',
        'public_key' => 'public-key',
        'status' => 'processed',
        'created_on' => time(),
        'updated_on' => time(),
        'callback' => 'http://example.com/webhook',
    ]);

    $serialized = json_encode($webhook, JSON_THROW_ON_ERROR);

    expect($serialized)->not->toContain('tok_secret')
        ->and($serialized)->not->toContain('sig')
        ->and($serialized)->not->toContain('public-key');
});

it('refuses to mark a refunded purchase as paid', function (): void {
    $store = new StoreChipWebhookPayload;
    $id = '018f0000-0000-7000-8000-000000000173';

    $store->storePurchasePayload(storeChipPurchasePayload([
        'id' => $id,
        'status' => 'refunded',
    ]));

    $service = Mockery::mock(ChipCollectService::class);
    $service->shouldNotReceive('markPurchaseAsPaid');

    $action = new MarkPurchaseAsPaid($service, app(PurchaseMirror::class));

    expect(fn () => $action->handle($id))
        ->toThrow(ChipValidationException::class, 'cannot be marked as paid');
});

it('stores webhook client attachments without exposing them in serialization', function (): void {
    $strict = Model::preventsSilentlyDiscardingAttributes();
    Model::preventSilentlyDiscardingAttributes();

    try {
        $webhook = Webhook::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'event_type' => 'purchase.paid',
            'payload' => ['id' => 'purchase-attachments'],
            'headers' => [],
            'attachments' => ['private/webhook-attachment.txt'],
        ]);

        $stored = $webhook->fresh();

        expect($stored->getAttribute('attachments'))->toBe(['private/webhook-attachment.txt'])
            ->and($stored->toArray())->not->toHaveKey('attachments');
    } finally {
        Model::preventSilentlyDiscardingAttributes($strict);
    }
});

it('persists payment failure_reason through the webhook router', function (): void {
    $payload = WebhookFactory::purchasePaymentFailure([
        'id' => '01920000-0000-7000-8000-000000009901',
        'brand_id' => '01920000-0000-7000-8000-000000009902',
        'transaction_data' => [
            'attempts' => [[
                'type' => 'execute',
                'successful' => false,
                'error' => [
                    'code' => 'validation_cvc_invalid',
                    'message' => '`cvc` is invalid',
                ],
            ]],
        ],
    ]);

    $result = app(WebhookRouter::class)->route(
        'purchase.payment_failure',
        EnrichedWebhookPayload::fromPayload('purchase.payment_failure', $payload),
    );

    $purchase = Purchase::query()->findOrFail($payload['id']);

    expect($result->isHandled())->toBeTrue()
        ->and($purchase->status)->toBe('error')
        ->and($purchase->failure_reason)->toBe('`cvc` is invalid');
});
