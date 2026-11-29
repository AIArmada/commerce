<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Chip\Events\PurchasePaid;
use AIArmada\Chip\Facades\Chip;
use AIArmada\Chip\Features\Collect\Models\Payment as ChipPayment;
use AIArmada\Chip\Features\Collect\Models\Purchase as ChipPurchase;
use AIArmada\Chip\Testing\WebhookSimulator;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Orders\Contracts\OrderAdministration;
use AIArmada\Orders\Contracts\OrderPaymentConfirmation;
use AIArmada\Orders\Models\Order;
use App\Listeners\HandleChipPaymentSuccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('payment success simulates CHIP webhook without morph map violations', function (): void {
    /** @var \App\Models\User&\Illuminate\Contracts\Auth\Authenticatable $owner */
    $owner = \App\Models\User::factory()->create([
        'email' => 'admin@commerce.demo',
    ]);

    OwnerContext::setForRequest($owner);

    $order = OwnerContext::withOwner($owner, function () use ($owner): Order {
        $order = Order::create([
            'order_number' => 'ORD-DEMO-'.Str::upper(Str::random(8)),
            'status' => 'pending_payment',
            'subtotal' => 10_00,
            'discount_total' => 0,
            'shipping_total' => 0,
            'tax_total' => 0,
            'grand_total' => 10_00,
            'currency' => 'MYR',
            'metadata' => [
                'chip_purchase_id' => 'demo-purchase-123',
            ],
        ]);

        if ($order->owner_id === null) {
            $order->assignOwner($owner);
            $order->save();
        }

        app(OrderAdministration::class)->addAddress((string) $order->getKey(), [
            'first_name' => 'Demo',
            'last_name' => 'Buyer',
            'line1' => '1 Jalan Demo',
            'line2' => null,
            'city' => 'Kuala Lumpur',
            'state' => 'WP Kuala Lumpur',
            'postcode' => '50000',
            'country' => 'MY',
            'email' => 'demo-buyer@example.com',
        ], 'shipping');

        return $order;
    });

    /** @var \Tests\TestCase $this */
    $this->actingAs($owner)
        ->get(route('shop.payment.success', $order))
        ->assertOk();

    $order->refresh();

    expect($order->paid_at)->not()->toBeNull();
    expect($order->payments()->count())->toBeGreaterThan(0);

    OwnerContext::withOwner($owner, function () use ($order): void {
        expect(ChipPurchase::query()->find('demo-purchase-123'))->not()->toBeNull();
        expect(ChipPayment::query()->where('purchase_id', 'demo-purchase-123')->exists())->toBeTrue();
        expect(JntOrder::query()->where('order_id', $order->order_number)->exists())->toBeTrue();
    });
});

test('payment success replays a real CHIP purchase into local storage before rendering', function (): void {
    /** @var \App\Models\User&\Illuminate\Contracts\Auth\Authenticatable $owner */
    $owner = \App\Models\User::factory()->create([
        'email' => 'admin@commerce.demo',
    ]);

    OwnerContext::setForRequest($owner);

    $order = OwnerContext::withOwner($owner, function () use ($owner): Order {
        $order = Order::create([
            'order_number' => 'ORD-DEMO-' . Str::upper(Str::random(8)),
            'status' => 'pending_payment',
            'subtotal' => 10_00,
            'discount_total' => 0,
            'shipping_total' => 0,
            'tax_total' => 0,
            'grand_total' => 10_00,
            'currency' => 'MYR',
            'metadata' => [
                'chip_purchase_id' => 'live-purchase-123',
            ],
        ]);

        if ($order->owner_id === null) {
            $order->assignOwner($owner);
            $order->save();
        }

        app(OrderAdministration::class)->addAddress((string) $order->getKey(), [
            'first_name' => 'Demo',
            'last_name' => 'Buyer',
            'line1' => '1 Jalan Demo',
            'line2' => null,
            'city' => 'Kuala Lumpur',
            'state' => 'WP Kuala Lumpur',
            'postcode' => '50000',
            'country' => 'MY',
            'email' => 'demo-buyer@example.com',
        ], 'shipping');

        return $order;
    });

    $purchase = WebhookSimulator::paid()
        ->purchaseId('live-purchase-123')
        ->reference($order->order_number)
        ->amount($order->grand_total)
        ->customer('demo-buyer@example.com', 'Demo Buyer', '+60123456789')
        ->with([
            'purchase' => [
                'metadata' => [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                ],
            ],
        ])
        ->fpx()
        ->isTest()
        ->toPurchase();

    Chip::shouldReceive('getPurchase')
        ->once()
        ->with('live-purchase-123')
        ->andReturn($purchase);

    /** @var \Tests\TestCase $this */
    $this->actingAs($owner)
        ->get(route('shop.payment.success', $order))
        ->assertOk();

    $order->refresh();

    expect($order->paid_at)->not()->toBeNull();

    OwnerContext::withOwner($owner, function () use ($order): void {
        expect(ChipPurchase::query()->find('live-purchase-123'))->not()->toBeNull();
        expect(ChipPayment::query()->where('purchase_id', 'live-purchase-123')->exists())->toBeTrue();
        expect(JntOrder::query()->where('order_id', $order->order_number)->exists())->toBeTrue();
    });
});

test('replayed partial CHIP payment does not create a shipment', function (): void {
    $owner = \App\Models\User::factory()->create();

    OwnerContext::withOwner($owner, function (): void {
        $order = Order::create([
            'order_number' => 'ORD-DEMO-PARTIAL-CHIP',
            'status' => 'pending_payment',
            'subtotal' => 1000,
            'grand_total' => 1000,
            'currency' => 'MYR',
        ]);

        app(OrderAdministration::class)->addAddress((string) $order->getKey(), [
            'first_name' => 'Demo',
            'last_name' => 'Buyer',
            'line1' => '1 Jalan Demo',
            'city' => 'Kuala Lumpur',
            'postcode' => '50000',
            'country' => 'MY',
        ], 'shipping');

        app(OrderPaymentConfirmation::class)->confirm(
            orderId: (string) $order->getKey(),
            transactionId: 'partial-purchase',
            gateway: 'chip',
            amount: 500,
        );

        $purchase = WebhookSimulator::paid()
            ->purchaseId('partial-purchase')
            ->reference($order->order_number)
            ->amount(500)
            ->toPurchase();

        app(HandleChipPaymentSuccess::class)->handle(new PurchasePaid($purchase, []));

        expect($order->fresh()->isPaid())->toBeFalse()
            ->and(JntOrder::query()->where('order_id', $order->order_number)->exists())->toBeFalse();
    });
});
