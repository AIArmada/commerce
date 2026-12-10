<?php

declare(strict_types=1);

use AIArmada\Chip\Data\EnrichedWebhookPayload;
use AIArmada\Chip\Data\WebhookResult;
use AIArmada\Chip\Events\PaymentRefunded;
use AIArmada\Chip\Events\PurchasePaid;
use AIArmada\Chip\Events\PurchasePendingRefund;
use AIArmada\Chip\Events\WebhookReceived;
use AIArmada\Chip\Features\Collect\Models\Purchase;
use AIArmada\Chip\Features\WebhookDelivery\Actions\WebhookRetryManager;
use AIArmada\Chip\Testing\WebhookFactory;
use AIArmada\Chip\Webhooks\Handlers\PurchasePaidHandler;
use AIArmada\Chip\Webhooks\WebhookRouter;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookCallRecord;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('chip.owner.enabled', false);
});

describe('WebhookRouter', function (): void {
    it('replays purchase.paid through the dispatcher fallback', function (): void {
        $router = new WebhookRouter;
        $payload = EnrichedWebhookPayload::fromPayload('purchase.paid', WebhookFactory::purchasePaid());

        Event::fake([WebhookReceived::class, PurchasePaid::class]);

        $result = $router->route('purchase.paid', $payload);

        expect($result)->toBeInstanceOf(WebhookResult::class)
            ->and($result->isHandled())->toBeTrue();

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->eventType === 'purchase.paid');
        Event::assertDispatched(PurchasePaid::class);
    });

    it('returns skipped for unknown events', function (): void {
        $router = new WebhookRouter;
        $payload = new EnrichedWebhookPayload(
            event: 'unknown.event',
            rawPayload: [],
        );

        $result = $router->route('unknown.event', $payload);

        expect($result->isSkipped())->toBeTrue()
            ->and($result->message)->toContain('No handler');
    });

    it('can check if handler exists', function (): void {
        $router = new WebhookRouter;

        expect($router->hasHandler('purchase.paid'))->toBeTrue()
            ->and($router->hasHandler('purchase.pending_refund'))->toBeTrue()
            ->and($router->hasHandler('unknown.event'))->toBeFalse();
    });

    it('can register custom handler', function (): void {
        $router = new WebhookRouter;
        $router->registerHandler('custom.event', PurchasePaidHandler::class);

        expect($router->hasHandler('custom.event'))->toBeTrue();
    });

    it('returns all registered handlers', function (): void {
        $router = new WebhookRouter;
        $handlers = $router->getHandlers();

        expect($handlers)->toBeArray()->toBeEmpty();
        expect($router->hasHandler('payout.success'))->toBeTrue()
            ->and($router->hasHandler('payment.chargeback_reversed'))->toBeTrue()
            ->and($router->hasHandler('send_instruction.completed'))->toBeFalse();
    });

    it('replays pending refund events through the dispatcher fallback', function (): void {
        $router = new WebhookRouter;
        $payload = EnrichedWebhookPayload::fromPayload('purchase.pending_refund', WebhookFactory::purchasePendingRefund());

        Event::fake([WebhookReceived::class, PurchasePendingRefund::class]);

        $result = $router->route('purchase.pending_refund', $payload);

        expect($result->isHandled())->toBeTrue();

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->eventType === 'purchase.pending_refund');
        Event::assertDispatched(PurchasePendingRefund::class);
    });

    it('replays payment.refunded through the dispatcher fallback', function (): void {
        $router = new WebhookRouter;
        $payload = EnrichedWebhookPayload::fromPayload('payment.refunded', WebhookFactory::paymentRefunded());

        Event::fake([WebhookReceived::class, PaymentRefunded::class]);

        $result = $router->route('payment.refunded', $payload);

        expect($result->isHandled())->toBeTrue();

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->eventType === 'payment.refunded');
        Event::assertDispatched(PaymentRefunded::class, fn (PaymentRefunded $event): bool => $event->getPurchaseId() !== null);
    });
});

describe('WebhookRetryManager', function (): void {
    it('calculates next retry delay', function (): void {
        $manager = app(WebhookRetryManager::class);

        $dto = fn (int $retryCount): WebhookCallRecord => new WebhookCallRecord(
            id: 1,
            name: 'chip.webhook',
            url: '',
            headers: null,
            payload: null,
            attachments: null,
            exception: null,
            status: 'failed',
            eventType: 'purchase.paid',
            eventId: null,
            retryCount: $retryCount,
            lastRetryAt: null,
            processedAt: null,
            failedAt: null,
            createdAt: null,
            updatedAt: null,
            ownerType: null,
            ownerId: null,
            attributes: [],
        );

        expect($manager->getNextRetryDelay($dto(0)))->toBe(60)
            ->and($manager->getNextRetryDelay($dto(1)))->toBe(300)
            ->and($manager->getNextRetryDelay($dto(2)))->toBe(900);
    });

    it('retries supported dispatcher events without explicit handlers', function (): void {
        Event::fake([WebhookReceived::class, PurchasePendingRefund::class]);

        $manager = app(WebhookRetryManager::class);

        $webhook = $this->storeChipWebhook([
            'title' => 'Pending refund webhook',
            'event_type' => 'purchase.pending_refund',
            'events' => ['purchase.pending_refund'],
            'payload' => WebhookFactory::purchasePendingRefund([
                'id' => (string) Str::uuid(),
            ]),
            'status' => 'failed',
            'retry_count' => 0,
            'created_on' => time(),
            'updated_on' => time(),
            'callback' => 'http://example.com/webhook',
        ]);

        $result = $manager->retry($webhook);

        expect($result->isHandled())->toBeTrue();

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->eventType === 'purchase.pending_refund');
        Event::assertDispatched(PurchasePendingRefund::class);

        $webhook = $this->findChipWebhook($webhook->id);

        expect($webhook?->status)->toBe('processed')
            ->and($webhook?->extension('processed'))->toBeTrue();
    });

    it('replays dispatcher-backed events inside the explicitly selected owner context', function (): void {
        config()->set('chip.owner.enabled', true);

        $owner = User::query()->create([
            'name' => 'Retry Owner',
            'email' => 'retry-owner@example.com',
            'password' => 'secret',
        ]);

        $purchaseId = (string) Str::uuid();

        $manager = app(WebhookRetryManager::class);

        $webhook = OwnerContext::withOwner($owner, function () use ($owner, $purchaseId): WebhookCallRecord {
            return $this->storeChipWebhook([
                'title' => 'Owned pending refund webhook',
                'event_type' => 'purchase.pending_refund',
                'events' => ['purchase.pending_refund'],
                'payload' => WebhookFactory::purchasePendingRefund([
                    'id' => $purchaseId,
                    '__owner_type' => $owner->getMorphClass(),
                    '__owner_id' => (string) $owner->getKey(),
                ]),
                'status' => 'failed',
                'retry_count' => 0,
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);
        });

        OwnerContext::withOwner(null, function () use ($manager, $webhook): void {
            expect($manager->retry($webhook)->isSkipped())->toBeTrue();
        });

        OwnerContext::withOwner($owner, function () use ($manager, $webhook): void {
            $result = $manager->retry($webhook);

            expect($result->isHandled())->toBeTrue();
        });

        $storedPurchase = Purchase::query()
            ->withoutOwnerScope()
            ->find($purchaseId);

        expect($storedPurchase)->not->toBeNull()
            ->and($storedPurchase?->owner_type)->toBe($owner->getMorphClass())
            ->and($storedPurchase?->owner_id)->toBe((string) $owner->getKey());
    });
});
