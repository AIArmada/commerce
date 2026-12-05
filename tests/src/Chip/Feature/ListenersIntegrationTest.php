<?php

declare(strict_types=1);

use AIArmada\Chip\EntryPoints\Listeners\StoreWebhookData;
use AIArmada\Chip\Events\WebhookReceived;
use AIArmada\Chip\Features\Collect\Models\Client;
use AIArmada\Chip\Features\Collect\Models\Payment;
use AIArmada\Chip\Features\Collect\Models\Purchase;
use AIArmada\Chip\Testing\WebhookFactory;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

describe('StoreWebhookData Listener', function (): void {
    beforeEach(function (): void {
        $this->listener = app(StoreWebhookData::class);
        Config::set('chip.webhooks.store_webhooks', true);
    });

    describe('configuration checks', function (): void {
        it('only processes purchase type webhooks', function (): void {
            $initialPurchaseCount = Purchase::count();

            $event = WebhookReceived::fromPayload([
                ...WebhookFactory::payoutSuccess(['id' => '018f0000-0000-7000-8000-000000000360']),
            ]);

            $this->listener->handle($event);

            expect(Purchase::count())->toBe($initialPurchaseCount);
            expect(Purchase::find('018f0000-0000-7000-8000-000000000360'))->toBeNull();
        });

        it('skips when no id in payload', function (): void {
            Log::shouldReceive('warning')
                ->once()
                ->with('CHIP: Purchase resource must contain a type and ID');

            $event = new WebhookReceived(
                eventType: 'purchase.paid',
                payload: [
                    'type' => 'purchase',
                    'status' => 'paid',
                    'created_on' => time(),
                    'updated_on' => time(),
                ],
            );

            $initialCount = Purchase::count();
            $this->listener->handle($event);

            expect(Purchase::count())->toBe($initialCount);
        });

        it('skips when type is not purchase', function (): void {
            $event = new WebhookReceived(
                eventType: 'unknown.event',
                payload: [
                    'id' => 'unknown-123',
                    'type' => 'unknown_resource',
                    'created_on' => time(),
                    'updated_on' => time(),
                ],
            );

            $initialCount = Purchase::count();
            $this->listener->handle($event);

            expect(Purchase::count())->toBe($initialCount);
        });
    });

    describe('store_webhooks config toggle', function (): void {
        it('returns early when store_webhooks is false', function (): void {
            Config::set('chip.webhooks.store_webhooks', false);

            $event = new WebhookReceived(
                eventType: 'purchase.paid',
                payload: [
                    'id' => '018f0000-0000-7000-8000-000000000361',
                    'type' => 'purchase',
                    'status' => 'paid',
                    'brand_id' => '018f0000-0000-7000-8000-000000000368',
                    'created_on' => time(),
                    'updated_on' => time(),
                ],
            );

            $initialCount = Purchase::count();
            $this->listener->handle($event);

            expect(Purchase::count())->toBe($initialCount);
            expect(Purchase::find('018f0000-0000-7000-8000-000000000361'))->toBeNull();
        });
    });

    describe('persistence regressions', function (): void {
        it('stores purchases with default refund availability when the payload omits it', function (): void {
            $payload = WebhookFactory::purchasePaid([
                'id' => '018f0000-0000-7000-8000-000000000362',
            ]);
            unset($payload['refund_availability']);

            $this->listener->handle(WebhookReceived::fromPayload($payload));

            $purchase = Purchase::find('018f0000-0000-7000-8000-000000000362');

            expect($purchase)->not->toBeNull()
                ->and($purchase?->refund_availability)->toBe('all');
        });

        it('does not regress a newer paid purchase or its client from an older snapshot', function (): void {
            $paid = WebhookFactory::purchasePaid([
                'id' => '018f0000-0000-7000-8000-000000000363',
                'client_id' => '01920000-0000-7000-8000-000000000713',
                'updated_on' => 1704070800,
                'client' => ['email' => 'new@example.com', 'full_name' => 'New Name'],
            ]);

            $stale = array_replace($paid, [
                'status' => 'created',
                'updated_on' => 1704067200,
                'client' => ['email' => 'old@example.com', 'full_name' => 'Old Name'],
            ]);

            $this->listener->handle(WebhookReceived::fromPayload($paid));
            $this->listener->handle(WebhookReceived::fromPayload($stale));

            $purchase = Purchase::findOrFail('018f0000-0000-7000-8000-000000000363');
            expect($purchase->status)->toBe('paid')
                ->and($purchase->getRawOriginal('updated_on'))->toBe(1704070800)
                ->and(Client::findOrFail('01920000-0000-7000-8000-000000000713')->email)->toBe('new@example.com');
        });

        it('does not create duplicate payment rows when the same webhook is stored twice', function (): void {
            $payload = WebhookFactory::purchasePaid([
                'id' => '018f0000-0000-7000-8000-000000000364',
                'client_id' => '01920000-0000-7000-8000-000000000714',
            ]);

            $event = WebhookReceived::fromPayload($payload);

            $this->listener->handle($event);
            $this->listener->handle($event);

            $payments = Payment::query()
                ->where('purchase_id', '018f0000-0000-7000-8000-000000000364')
                ->get();

            expect($payments)->toHaveCount(1)
                ->and($payments->sole()->amount)->toBe($payload['payment']['amount']);
        });

        it('stores distinct completed refunds by remote payment id', function (): void {
            $purchaseId = '018f0000-0000-7000-8000-000000000365';
            $firstPaymentId = (string) Str::uuid();
            $secondPaymentId = (string) Str::uuid();

            $firstPayload = WebhookFactory::make()
                ->refunded()
                ->with([
                    'id' => $firstPaymentId,
                    'related_to' => [
                        'type' => 'purchase',
                        'id' => $purchaseId,
                    ],
                    'payment' => [
                        'amount' => 500,
                        'currency' => 'MYR',
                        'net_amount' => 500,
                        'fee_amount' => 0,
                        'pending_amount' => 0,
                    ],
                ])
                ->toArray();

            $secondPayload = WebhookFactory::make()
                ->refunded()
                ->with([
                    'id' => $secondPaymentId,
                    'related_to' => [
                        'type' => 'purchase',
                        'id' => $purchaseId,
                    ],
                    'payment' => [
                        'amount' => 500,
                        'currency' => 'MYR',
                        'net_amount' => 500,
                        'fee_amount' => 0,
                        'pending_amount' => 0,
                    ],
                ])
                ->toArray();

            $this->listener->handle(WebhookReceived::fromPayload($firstPayload));
            $this->listener->handle(WebhookReceived::fromPayload($secondPayload));

            $payments = Payment::query()
                ->where('purchase_id', $purchaseId)
                ->orderBy('id')
                ->get();

            expect($payments)->toHaveCount(2)
                ->and($payments->pluck('id')->all())
                ->toBe(collect([$firstPaymentId, $secondPaymentId])->sort()->values()->all());
        });

        it('allows the same client email to be stored for different owners', function (): void {
            config()->set('chip.owner.enabled', true);

            $ownerOne = User::query()->create([
                'name' => 'Owner One',
                'email' => 'owner-one@example.com',
                'password' => 'secret',
            ]);

            $ownerTwo = User::query()->create([
                'name' => 'Owner Two',
                'email' => 'owner-two@example.com',
                'password' => 'secret',
            ]);

            $sharedEmail = 'shared-client@example.com';

            $payloadOne = WebhookFactory::purchasePaid([
                'id' => '018f0000-0000-7000-8000-000000000366',
                'client_id' => '01920000-0000-7000-8000-000000000715',
                'client' => [
                    'email' => $sharedEmail,
                    'full_name' => 'Shared Client One',
                ],
            ]);

            $payloadTwo = WebhookFactory::purchasePaid([
                'id' => '018f0000-0000-7000-8000-000000000367',
                'client_id' => '01920000-0000-7000-8000-000000000716',
                'client' => [
                    'email' => $sharedEmail,
                    'full_name' => 'Shared Client Two',
                ],
            ]);

            OwnerContext::withOwner($ownerOne, function () use ($payloadOne): void {
                $this->listener->handle(WebhookReceived::fromPayload($payloadOne));
            });

            OwnerContext::withOwner($ownerTwo, function () use ($payloadTwo): void {
                $this->listener->handle(WebhookReceived::fromPayload($payloadTwo));
            });

            $clients = Client::query()
                ->withoutOwnerScope()
                ->where('email', $sharedEmail)
                ->get();

            expect($clients)->toHaveCount(2)
                ->and(collect($clients->pluck('owner_id')->all())->sort()->values()->all())
                ->toBe(collect([(string) $ownerOne->getKey(), (string) $ownerTwo->getKey()])->sort()->values()->all());
        });
    });
});
