<?php

declare(strict_types=1);

use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Events\PaymentRefunded;
use AIArmada\Chip\Events\PayoutFailed;
use AIArmada\Chip\Events\PayoutPending;
use AIArmada\Chip\Events\PayoutSuccess;
use AIArmada\Chip\Events\PurchaseCancelled;
use AIArmada\Chip\Events\PurchaseCaptured;
use AIArmada\Chip\Events\PurchaseCreated;
use AIArmada\Chip\Events\PurchaseHold;
use AIArmada\Chip\Events\PurchasePaid;
use AIArmada\Chip\Events\PurchasePaymentFailure;
use AIArmada\Chip\Events\PurchasePendingExecute;
use AIArmada\Chip\Events\PurchasePreauthorized;
use AIArmada\Chip\Events\PurchaseRecurringTokenDeleted;
use AIArmada\Chip\Events\PurchaseReleased;
use AIArmada\Chip\Events\WebhookReceived;
use AIArmada\Chip\Features\Collect\Models\Purchase;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Jobs\ProcessChipWebhook;
use AIArmada\Chip\Features\WebhookDelivery\Models\Webhook;
use AIArmada\Chip\Features\WebhookDelivery\Queries\WebhookMonitor;
use AIArmada\Chip\Services\WebhookEventDispatcher;
use AIArmada\Chip\Testing\WebhookFactory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Spatie\WebhookClient\Models\WebhookCall;

describe('ProcessChipWebhook', function (): void {
    beforeEach(function (): void {
        Event::fake();

        if (! Schema::hasTable('webhook_calls')) {
            (require dirname(__DIR__, 4) . '/packages/commerce-support/database/migrations/1970_01_01_000004_create_webhook_calls_table.php.stub')->up();
            (require dirname(__DIR__, 4) . '/packages/chip/database/migrations/2000_07_01_000003_add_chip_webhook_columns_to_webhook_calls_table.php')->up();
        }
    });

    it('dispatches PurchaseCreated event', function (): void {
        $payload = [
            'event_type' => 'purchase.created',
            'type' => 'purchase',
            'id' => '11111111-1111-4111-8111-000000000001',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'status' => 'created',
            'is_test' => true,
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
            'client' => ['email' => 'test@example.com'],
        ];

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PurchaseCreated::class);
    });

    it('processes an identical webhook delivery only once', function (): void {
        $payload = [
            'event_type' => 'purchase.paid',
            'type' => 'purchase',
            'id' => '11111111-1111-4111-8111-000000000002',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'status' => 'paid',
            'is_test' => true,
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
            'client' => ['email' => 'test@example.com'],
        ];

        $firstWebhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $secondWebhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        (new ProcessChipWebhook($firstWebhookCall))->handle();
        (new ProcessChipWebhook($secondWebhookCall))->handle();

        Event::assertDispatchedTimes(PurchasePaid::class, 1);
    });

    it('does not collapse distinct events for the same purchase into a single delivery', function (): void {
        $payload = WebhookFactory::purchasePaid([
            'id' => '11111111-1111-4111-8111-000000000003',
            'updated_on' => 1704067200,
        ]);

        foreach ([1704067200, 1704070800] as $updatedOn) {
            $call = WebhookCall::create([
                'name' => Webhook::WEBHOOK_NAME,
                'url' => 'https://example.test/chip/webhooks',
                'payload' => array_replace($payload, ['updated_on' => $updatedOn]),
            ]);

            (new ProcessChipWebhook($call))->handle();
        }

        Event::assertDispatchedTimes(PurchasePaid::class, 2);
    });

    it('dispatches PurchasePaid event', function (): void {
        $payload = [
            'event_type' => 'purchase.paid',
            'type' => 'purchase',
            'id' => '11111111-1111-4111-8111-000000000001',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'status' => 'paid',
            'is_test' => true,
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
            'client' => ['email' => 'test@example.com'],
        ];

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PurchasePaid::class);
    });

    it('dispatches PurchaseCancelled event', function (): void {
        $payload = [
            'event_type' => 'purchase.cancelled',
            'type' => 'purchase',
            'id' => '11111111-1111-4111-8111-000000000001',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'status' => 'cancelled',
            'is_test' => true,
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
            'client' => ['email' => 'test@example.com'],
        ];

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PurchaseCancelled::class);
    });

    it('dispatches PurchasePaymentFailure event', function (): void {
        $payload = [
            'event_type' => 'purchase.payment_failure',
            'type' => 'purchase',
            'id' => '11111111-1111-4111-8111-000000000001',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'status' => 'error',
            'is_test' => true,
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
            'client' => ['email' => 'test@example.com'],
        ];

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PurchasePaymentFailure::class);
    });

    it('does not dispatch for unknown event types', function (): void {
        $payload = [
            'event_type' => 'unknown.event',
            'type' => 'purchase',
            'id' => '11111111-1111-4111-8111-000000000001',
        ];

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertNotDispatched(PurchasePaid::class);
        Event::assertNotDispatched(PurchaseCreated::class);
    });

    it('dispatches PayoutSuccess event', function (): void {
        $payload = WebhookFactory::payoutSuccess(['id' => '11111111-1111-4111-8111-000000000012']);

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PayoutSuccess::class);
    });

    it('dispatches PayoutFailed event', function (): void {
        $payload = WebhookFactory::payoutFailed(['id' => '11111111-1111-4111-8111-000000000013']);

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PayoutFailed::class);
    });

    it('dispatches PayoutPending event', function (): void {
        $payload = WebhookFactory::payoutPending(['id' => '11111111-1111-4111-8111-000000000014']);

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PayoutPending::class);
    });

    it('dispatches PurchaseHold event', function (): void {
        $payload = [
            'event_type' => 'purchase.hold',
            'type' => 'purchase',
            'id' => '11111111-1111-4111-8111-000000000001',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'status' => 'hold',
            'is_test' => true,
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
            'client' => ['email' => 'test@example.com'],
        ];

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PurchaseHold::class);
    });

    it('dispatches PurchaseCaptured event', function (): void {
        $payload = [
            'event_type' => 'purchase.captured',
            'type' => 'purchase',
            'id' => '11111111-1111-4111-8111-000000000001',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'status' => 'paid',
            'is_test' => true,
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
            'client' => ['email' => 'test@example.com'],
        ];

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PurchaseCaptured::class);
    });

    it('dispatches PurchaseReleased event', function (): void {
        $payload = [
            'event_type' => 'purchase.released',
            'type' => 'purchase',
            'id' => '11111111-1111-4111-8111-000000000001',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'status' => 'released',
            'is_test' => true,
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
            'client' => ['email' => 'test@example.com'],
        ];

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PurchaseReleased::class);
    });

    it('dispatches PurchasePreauthorized event', function (): void {
        $payload = [
            'event_type' => 'purchase.preauthorized',
            'type' => 'purchase',
            'id' => '11111111-1111-4111-8111-000000000001',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'status' => 'preauthorized',
            'is_test' => true,
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
            'client' => ['email' => 'test@example.com'],
        ];

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PurchasePreauthorized::class);
    });

    it('dispatches PaymentRefunded event', function (): void {
        $payload = [
            'event_type' => 'payment.refunded',
            'type' => 'payment',
            'id' => '11111111-1111-4111-8111-000000000008',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'status' => 'refunded',
            'is_test' => true,
            'created_on' => time(),
            'updated_on' => time(),
            'client' => ['email' => 'test@example.com'],
            'related_to' => ['type' => 'purchase', 'id' => '11111111-1111-4111-8111-000000000001'],
            'payment' => [
                'amount' => 10000,
                'currency' => 'MYR',
                'net_amount' => 10000,
                'fee_amount' => 0,
                'pending_amount' => 0,
                'payment_type' => 'refund',
                'is_outgoing' => true,
            ],
        ];

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PaymentRefunded::class, fn (PaymentRefunded $event): bool => $event->getPurchaseId() === '11111111-1111-4111-8111-000000000001'
            && $event->getAmount() === 10000);

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->payment !== null
            && $event->payment->getPaymentId() === '11111111-1111-4111-8111-000000000008'
            && $event->getPurchaseId() === '11111111-1111-4111-8111-000000000001');
    });

    it('synchronizes a local purchase for completed refund webhooks', function (): void {
        $purchase = tap(new Purchase, fn (Purchase $p) => $p->forceFill([
            'id' => '11111111-1111-4111-8111-000000000001',
            'type' => 'purchase',
            'status' => 'paid',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'company_id' => '11111111-1111-4111-8111-000000000006',
            'client_id' => '11111111-1111-4111-8111-000000000007',
            'created_on' => time(),
            'updated_on' => time(),
            'client' => ['email' => 'test@example.com'],
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
            'payment' => [
                'amount' => 10000,
                'currency' => 'MYR',
            ],
            'issuer_details' => [],
            'transaction_data' => [],
            'status_history' => [],
            'refund_availability' => 'all',
            'refundable_amount' => 10000,
            'refund_amount_minor' => 0,
            'platform' => 'test',
            'product' => 'chip',
            'send_receipt' => false,
            'is_test' => true,
            'is_recurring_token' => false,
            'skip_capture' => false,
            'force_recurring' => false,
            'marked_as_paid' => false,
        ])->save());

        $payload = [
            'event_type' => 'payment.refunded',
            'type' => 'payment',
            'id' => '11111111-1111-4111-8111-000000000009',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'status' => 'refunded',
            'is_test' => true,
            'created_on' => time(),
            'updated_on' => time(),
            'client' => ['email' => 'test@example.com'],
            'related_to' => ['type' => 'purchase', 'id' => '11111111-1111-4111-8111-000000000001'],
            'payment' => [
                'amount' => 3000,
                'currency' => 'MYR',
                'net_amount' => 3000,
                'fee_amount' => 0,
                'pending_amount' => 0,
                'payment_type' => 'refund',
                'is_outgoing' => true,
            ],
        ];

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        $purchase->refresh();

        expect($purchase->status)->toBe('refunded')
            ->and($purchase->refund_amount_minor)->toBe(3000)
            ->and($purchase->refundable_amount)->toBe(7000)
            ->and($purchase->refunded_at)->not->toBeNull();
    });

    it('accumulates refund totals when webhook payload storage is disabled', function (): void {
        config(['chip.webhooks.store_webhooks' => false]);

        $purchase = tap(new Purchase, fn (Purchase $p) => $p->forceFill([
            'id' => '11111111-1111-4111-8111-000000000004',
            'type' => 'purchase',
            'status' => 'paid',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'company_id' => '11111111-1111-4111-8111-000000000006',
            'client_id' => '11111111-1111-4111-8111-000000000007',
            'created_on' => time(),
            'updated_on' => time(),
            'client' => ['email' => 'test@example.com'],
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
            'payment' => [
                'amount' => 10000,
                'currency' => 'MYR',
            ],
            'issuer_details' => [],
            'transaction_data' => [],
            'status_history' => [],
            'refund_availability' => 'all',
            'refundable_amount' => 10000,
            'refund_amount_minor' => 0,
            'platform' => 'test',
            'product' => 'chip',
            'send_receipt' => false,
            'is_test' => true,
            'is_recurring_token' => false,
            'skip_capture' => false,
            'force_recurring' => false,
            'marked_as_paid' => false,
        ])->save());

        $firstWebhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => [
                'event_type' => 'payment.refunded',
                'type' => 'payment',
                'id' => '11111111-1111-4111-8111-000000000010',
                'brand_id' => '11111111-1111-4111-8111-000000000005',
                'status' => 'refunded',
                'is_test' => true,
                'created_on' => time(),
                'updated_on' => time(),
                'client' => ['email' => 'test@example.com'],
                'related_to' => ['type' => 'purchase', 'id' => $purchase->id],
                'payment' => [
                    'amount' => 4000,
                    'currency' => 'MYR',
                    'net_amount' => 4000,
                    'fee_amount' => 0,
                    'pending_amount' => 0,
                    'payment_type' => 'refund',
                    'is_outgoing' => true,
                ],
            ],
        ]);

        (new ProcessChipWebhook($firstWebhookCall))->handle();

        expect($firstWebhookCall->fresh()?->status)->toBe('processed')
            ->and((bool) $firstWebhookCall->fresh()?->getAttribute('verified'))->toBeTrue()
            ->and((bool) $firstWebhookCall->fresh()?->getAttribute('processed'))->toBeTrue();

        $secondWebhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => [
                'event_type' => 'payment.refunded',
                'type' => 'payment',
                'id' => '11111111-1111-4111-8111-000000000011',
                'brand_id' => '11111111-1111-4111-8111-000000000005',
                'status' => 'refunded',
                'is_test' => true,
                'created_on' => time(),
                'updated_on' => time(),
                'client' => ['email' => 'test@example.com'],
                'related_to' => ['type' => 'purchase', 'id' => $purchase->id],
                'payment' => [
                    'amount' => 6000,
                    'currency' => 'MYR',
                    'net_amount' => 6000,
                    'fee_amount' => 0,
                    'pending_amount' => 0,
                    'payment_type' => 'refund',
                    'is_outgoing' => true,
                ],
            ],
        ]);

        (new ProcessChipWebhook($secondWebhookCall))->handle();

        $purchase->refresh();

        expect($purchase->status)->toBe('refunded')
            ->and($purchase->refund_amount_minor)->toBe(10000)
            ->and($purchase->refundable_amount)->toBe(0)
            ->and($purchase->refunded_at)->not->toBeNull();
    });

    it('dispatches PurchasePendingExecute event', function (): void {
        $payload = [
            'event_type' => 'purchase.pending_execute',
            'type' => 'purchase',
            'id' => '11111111-1111-4111-8111-000000000001',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'status' => 'pending_execute',
            'is_test' => true,
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
            'client' => ['email' => 'test@example.com'],
        ];

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PurchasePendingExecute::class);
    });

    it('dispatches PurchaseRecurringTokenDeleted event', function (): void {
        $payload = [
            'event_type' => 'purchase.recurring_token_deleted',
            'type' => 'purchase',
            'id' => '11111111-1111-4111-8111-000000000001',
            'brand_id' => '11111111-1111-4111-8111-000000000005',
            'status' => 'paid',
            'is_test' => true,
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
            'client' => ['email' => 'test@example.com'],
        ];

        $webhookCall = WebhookCall::create([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/chip/webhooks',
            'payload' => $payload,
        ]);

        $processor = new ProcessChipWebhook($webhookCall);
        $processor->handle();

        Event::assertDispatched(PurchaseRecurringTokenDeleted::class);
    });

    describe('extractPurchase', function (): void {
        it('creates PurchaseData for purchase type payloads', function (): void {
            $payload = [
                'event_type' => 'purchase.paid',
                'type' => 'purchase',
                'id' => '11111111-1111-4111-8111-000000000001',
                'brand_id' => '11111111-1111-4111-8111-000000000005',
                'status' => 'paid',
                'is_test' => true,
                'purchase' => ['total' => 10000, 'currency' => 'MYR'],
                'client' => ['email' => 'test@example.com'],
            ];

            $dispatcher = app(WebhookEventDispatcher::class);
            $result = $dispatcher->extractPurchase($payload);

            expect($result)->toBeInstanceOf(PurchaseData::class);
        });

        it('returns null for non-purchase payloads', function (): void {
            $payload = [
                'event_type' => 'payout.success',
                'type' => 'payout',
                'id' => '11111111-1111-4111-8111-000000000015',
            ];

            $dispatcher = app(WebhookEventDispatcher::class);
            $result = $dispatcher->extractPurchase($payload);

            expect($result)->toBeNull();
        });
    });
});

describe('WebhookMonitor', function (): void {
    beforeEach(function (): void {
        $this->monitor = new WebhookMonitor;
    });

    describe('getHealth', function (): void {
        it('filters by since date', function (): void {
            Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['test' => 'data'],
                'status' => 'processed',
                'created_at' => now()->subDays(3),
                'created_on' => now()->subDays(3)->timestamp,
                'updated_on' => now()->subDays(3)->timestamp,
                'callback' => 'http://example.com/webhook',
            ]);

            Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['test' => 'data'],
                'status' => 'processed',
                'created_at' => now()->subHours(1),
                'created_on' => now()->subHours(1)->timestamp,
                'updated_on' => now()->subHours(1)->timestamp,
                'callback' => 'http://example.com/webhook',
            ]);

            $health = $this->monitor->getHealth(CarbonImmutable::now()->subDay());

            expect($health->total)->toBe(1);
        });

        it('returns zeros when no webhooks', function (): void {
            $health = $this->monitor->getHealth();

            expect($health->total)->toBe(0);
            expect($health->processed)->toBe(0);
            expect($health->failed)->toBe(0);
        });
    });

    describe('getEventDistribution', function (): void {
        it('returns event counts', function (): void {
            Webhook::forceCreate(['title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'payload' => [], 'status' => 'processed', 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']);
            Webhook::forceCreate(['title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'payload' => [], 'status' => 'processed', 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']);
            Webhook::forceCreate(['title' => 'Test Webhook', 'events' => ['purchase.cancelled'], 'event_type' => 'purchase.cancelled', 'payload' => [], 'status' => 'processed', 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']);

            $distribution = $this->monitor->getEventDistribution();

            expect($distribution)->toBeArray();
            expect($distribution['purchase.paid'])->toBe(2);
            expect($distribution['purchase.cancelled'])->toBe(1);
        });

        it('returns empty array when no webhooks', function (): void {
            $distribution = $this->monitor->getEventDistribution();

            expect($distribution)->toBeArray();
            expect($distribution)->toBeEmpty();
        });
    });

    describe('getFailureBreakdown', function (): void {
        it('returns failure counts by error', function (): void {
            Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => [],
                'status' => 'failed',
                'last_error' => 'Connection timeout',
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);

            Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => [],
                'status' => 'failed',
                'last_error' => 'Connection timeout',
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);

            Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => [],
                'status' => 'failed',
                'last_error' => 'Invalid signature',
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);

            $breakdown = $this->monitor->getFailureBreakdown();

            expect($breakdown)->toBeArray();
            expect($breakdown['Connection timeout'])->toBe(2);
            expect($breakdown['Invalid signature'])->toBe(1);
        });

        it('uses Unknown for null errors', function (): void {
            Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => [],
                'status' => 'failed',
                'last_error' => null,
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);

            $breakdown = $this->monitor->getFailureBreakdown();

            expect($breakdown['Unknown'])->toBe(1);
        });
    });

    describe('getPendingWebhooks', function (): void {
        it('returns pending webhooks', function (): void {
            Webhook::forceCreate(['title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'payload' => [], 'status' => 'pending', 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']);
            Webhook::forceCreate(['title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'payload' => [], 'status' => 'processed', 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']);

            $pending = $this->monitor->getPendingWebhooks();

            expect($pending)->toHaveCount(1);
            expect($pending->first()->status)->toBe('pending');
        });

        it('respects limit parameter', function (): void {
            Webhook::forceCreate(['title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'payload' => [], 'status' => 'pending', 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']);
            Webhook::forceCreate(['title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'payload' => [], 'status' => 'pending', 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']);
            Webhook::forceCreate(['title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'payload' => [], 'status' => 'pending', 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']);

            $pending = $this->monitor->getPendingWebhooks(2);

            expect($pending)->toHaveCount(2);
        });

        it('orders by oldest first', function (): void {
            $oldWebhook = Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => [],
                'status' => 'pending',
                'created_at' => now()->subHours(5),
                'created_on' => now()->subHours(5)->timestamp,
                'updated_on' => now()->subHours(5)->timestamp,
                'callback' => 'http://example.com/webhook',
            ]);

            $newWebhook = Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => [],
                'status' => 'pending',
                'created_at' => now()->subHour(),
                'created_on' => now()->subHour()->timestamp,
                'updated_on' => now()->subHour()->timestamp,
                'callback' => 'http://example.com/webhook',
            ]);

            $pending = $this->monitor->getPendingWebhooks();

            expect($pending->first()->id)->toBe($oldWebhook->id);
        });
    });

    describe('getRecentFailures', function (): void {
        it('returns failed webhooks', function (): void {
            Webhook::forceCreate(['title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'payload' => [], 'status' => 'failed', 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']);
            Webhook::forceCreate(['title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'payload' => [], 'status' => 'processed', 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']);

            $failures = $this->monitor->getRecentFailures();

            expect($failures)->toHaveCount(1);
            expect($failures->first()->status)->toBe('failed');
        });

        it('respects limit parameter', function (): void {
            Webhook::forceCreate(['title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'payload' => [], 'status' => 'failed', 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']);
            Webhook::forceCreate(['title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'payload' => [], 'status' => 'failed', 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']);
            Webhook::forceCreate(['title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'payload' => [], 'status' => 'failed', 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']);

            $failures = $this->monitor->getRecentFailures(2);

            expect($failures)->toHaveCount(2);
        });

        it('orders by newest first', function (): void {
            $oldWebhook = Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => [],
                'status' => 'failed',
                'created_at' => now()->subHours(5),
                'created_on' => now()->subHours(5)->timestamp,
                'updated_on' => now()->subHours(5)->timestamp,
                'callback' => 'http://example.com/webhook',
            ]);

            $newWebhook = Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => [],
                'status' => 'failed',
                'created_at' => now()->subHour(),
                'created_on' => now()->subHour()->timestamp,
                'updated_on' => now()->subHour()->timestamp,
                'callback' => 'http://example.com/webhook',
            ]);

            $failures = $this->monitor->getRecentFailures();

            expect($failures->first()->id)->toBe($newWebhook->id);
        });
    });
});
