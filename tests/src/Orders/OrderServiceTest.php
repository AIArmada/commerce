<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\ConditionPresets;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\Fixtures\TestOwner;
use AIArmada\Orders\Contracts\OrderAdministration;
use AIArmada\Orders\Enums\PaymentStatus;
use AIArmada\Orders\Features\Lifecycle\Actions\CreateOrder;
use AIArmada\Orders\Features\Lifecycle\Actions\CreateOrderFromCart;
use AIArmada\Orders\Features\Lifecycle\Actions\DeliveryConfirmed;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderCanceled;
use AIArmada\Orders\Features\Lifecycle\Actions\ShipmentCreated;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderPayment;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderRefund;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderPayment;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Created;
use AIArmada\Orders\States\Delivered;
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Orders\States\Processing;
use AIArmada\Orders\States\Refunded;
use AIArmada\Orders\States\Returned;
use AIArmada\Orders\States\Shipped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\Cart\InMemoryStorage;

beforeEach(function (): void {
    config()->set('orders.owner.enabled', false);
    config()->set('orders.owner.auto_assign_on_create', false);
});

describe('Order actions', function (): void {
    describe('Order Creation', function (): void {
        it('ignores caller-supplied owner fields and assigns current owner context', function (): void {
            config()->set('orders.owner.enabled', true);
            config()->set('orders.owner.auto_assign_on_create', true);

            Schema::dropIfExists('test_owners');
            Schema::create('test_owners', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->timestamps();
            });

            $ownerA = TestOwner::query()->create(['name' => 'Owner A']);
            $ownerB = TestOwner::query()->create(['name' => 'Owner B']);

            app()->instance(OwnerResolverInterface::class, new class($ownerA) implements OwnerResolverInterface
            {
                public function __construct(
                    private readonly ?Model $owner,
                ) {}

                public function resolve(): ?RecordReference
                {
                    return EloquentRecordReference::fromModel($this->owner);
                }
            });

            $order = app(CreateOrder::class)->execute([
                'order_number' => 'ORD-SVC-OWNER-' . uniqid(),
                'owner_type' => $ownerB->getMorphClass(),
                'owner_id' => $ownerB->getKey(),
                'subtotal' => 10000,
                'grand_total' => 10000,
                'currency' => 'MYR',
            ], [
                [
                    'name' => 'Product 1',
                    'quantity' => 1,
                    'unit_price' => 10000,
                    'tax_amount' => 0,
                ],
            ]);

            expect($order->owner_type)->toBe($ownerA->getMorphClass())
                ->and($order->owner_id)->toBe($ownerA->getKey());
        });

        it('can create an order with items and addresses', function (): void {
            $orderData = [
                'order_number' => 'ORD-SVC1-' . uniqid(),
                'subtotal' => 10000,
                'shipping_total' => 500,
                'tax_total' => 600,
                'grand_total' => 11100,
                'currency' => 'MYR',
                'notes' => 'Test order',
            ];

            $items = [
                [
                    'name' => 'Product 1',
                    'quantity' => 2,
                    'unit_price' => 2500,
                    'tax_amount' => 300,
                ],
                [
                    'name' => 'Product 2',
                    'quantity' => 1,
                    'unit_price' => 5000,
                    'tax_amount' => 300,
                ],
            ];

            $billingAddress = [
                'first_name' => 'John',
                'last_name' => 'Doe',
                'line1' => '123 Billing St',
                'city' => 'KL',
                'postcode' => '50000',
                'country' => 'MY',
            ];

            $shippingAddress = [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'line1' => '456 Shipping St',
                'city' => 'Penang',
                'postcode' => '10000',
                'country' => 'MY',
            ];

            $order = OwnerContext::withOwner(null, function () use ($orderData, $items, $billingAddress, $shippingAddress): Order {
                return app(CreateOrder::class)->execute($orderData, $items, $billingAddress, $shippingAddress);
            });

            expect($order)->toBeInstanceOf(Order::class)
                ->and($order->order_number)->toBe($orderData['order_number'])
                ->and($order->status)->toBeInstanceOf(PendingPayment::class)
                ->and($order->items)->toHaveCount(2);

            OwnerContext::withOwner(null, function () use ($order): void {
                expect($order->primaryAddress('billing'))->not->toBeNull()
                    ->and($order->primaryAddress('shipping'))->not->toBeNull()
                    ->and(data_get($order->primaryAddress('billing')?->metadata, Order::ADDRESS_CONTACT_METADATA_KEY . '.first_name'))->toBe('John')
                    ->and(data_get($order->primaryAddress('shipping')?->metadata, Order::ADDRESS_CONTACT_METADATA_KEY . '.first_name'))->toBe('Jane');
            });
        });

        it('can add items to an order', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-SVC2-' . uniqid(),
                'status' => Created::class,
                'currency' => 'MYR',
                'subtotal' => 0,
                'grand_total' => 0,
            ]);

            $itemData = [
                'name' => 'Test Product',
                'quantity' => 3,
                'unit_price' => 2000,
                'tax_amount' => 180,
                'sku' => 'TEST-001',
            ];

            $item = $order->items()->findOrFail(app(OrderAdministration::class)->addItem((string) $order->getKey(), $itemData));

            expect($item->name)->toBe('Test Product')
                ->and($item->quantity)->toBe(3)
                ->and($item->unit_price)->toBe(2000)
                ->and($item->total)->toBe(6180);
        });

        it('can add addresses to an order', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-SVC3-' . uniqid(),
                'status' => Created::class,
                'currency' => 'MYR',
                'subtotal' => 0,
                'grand_total' => 0,
            ]);

            $addressData = [
                'first_name' => 'John',
                'last_name' => 'Smith',
                'line1' => '789 Test Ave',
                'city' => 'JB',
                'postcode' => '80000',
                'country' => 'MY',
                'phone' => '0123456789',
            ];
            $addressSnapshot = $addressData;

            app(OrderAdministration::class)->addAddress((string) $order->getKey(), $addressData, 'billing');

            $order->refresh();

            expect($order->primaryAddress('billing'))->not->toBeNull()
                ->and(data_get($order->primaryAddress('billing')?->metadata, Order::ADDRESS_CONTACT_METADATA_KEY . '.first_name'))->toBe('John')
                ->and(data_get($order->primaryAddress('billing')?->metadata, Order::ADDRESS_CONTACT_METADATA_KEY . '.phone'))->toBe('0123456789')
                ->and($addressData)->toBe($addressSnapshot);
        });
    });

    describe('Order Operations', function (): void {
        it('can recalculate order totals', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-SVC4-' . uniqid(),
                'status' => Created::class,
                'currency' => 'MYR',
                'subtotal' => 0,
                'grand_total' => 0,
            ]);

            app(OrderAdministration::class)->addItem((string) $order->getKey(), [
                'name' => 'Item 1',
                'quantity' => 1,
                'unit_price' => 5000,
                'tax_amount' => 300,
            ]);

            app(OrderAdministration::class)->addItem((string) $order->getKey(), [
                'name' => 'Item 2',
                'quantity' => 2,
                'unit_price' => 2500,
                'tax_amount' => 150,
            ]);

            $order->shipping_total = 500;
            $order->discount_total = 200;
            $order->save();

            app(OrderAdministration::class)->recalculateTotals((string) $order->getKey());
            $updatedOrder = $order->refresh();

            expect($updatedOrder->subtotal)->toBe(10000)
                ->and($updatedOrder->tax_total)->toBe(450)
                ->and($updatedOrder->grand_total)->toBe(10750);
        });

        it('maps the typed cart contract through a cart manager', function (): void {
            $cart = new Cart(new InMemoryStorage, 'cart_123');
            $cart->setMetadata('currency', 'MYR');
            $cart->add('01920000-0000-7000-8000-000000000719', 'Test Product', 8000, 2, [
                'sku' => 'TEST-001',
                'options' => ['color' => 'red'],
                'metadata' => ['custom' => 'data'],
            ]);
            $cart->addDiscount('promotion', '2000');
            $cart->addShipping('shipping', 1000);
            $cart->addTax('tax', '1200');

            $cartManager = Mockery::mock(CartManagerInterface::class);
            $cartManager->expects('getCurrentCart')->once()->andReturn($cart);

            $customer = new class extends Model
            {
                protected $table = 'users';

                public function getKey()
                {
                    return '01920000-0000-7000-8000-000000004701';
                }

                public function getMorphClass()
                {
                    return 'User';
                }
            };

            $billingAddress = [
                'first_name' => 'John',
                'last_name' => 'Cart',
                'line1' => '123 Cart Street',
                'city' => 'Cart City',
                'postcode' => '12345',
                'country' => 'MY',
            ];

            $order = OwnerContext::withOwner(null, function () use ($cartManager, $customer, $billingAddress): Order {
                return app(CreateOrderFromCart::class)->execute(
                    $cartManager,
                    $customer,
                    $billingAddress,
                    sessionId: 'session-cart-123',
                );
            });

            expect($order)
                ->toBeInstanceOf(Order::class)
                ->and($order->subtotal)->toBe((int) $cart->getItems()->sum(fn ($item): int => $item->getRawSubtotalWithoutConditions()))
                ->and($order->discount_total)->toBe(
                    $cart->getItems()->getTotalDiscount()
                    + $cart->getConditionsByType('discount')->getTotalDiscount($cart->getRawSubtotal()),
                )
                ->and($order->shipping_total)->toBe(
                    $cart->getConditionsByType('shipping')->getTotalCharges($cart->getRawSubtotal()),
                )
                ->and($order->tax_total)->toBe(
                    $cart->getConditionsByType('tax')->getTotalCharges($cart->getRawSubtotal()),
                )
                ->and($order->grand_total)->toBe($cart->getRawTotal())
                ->and($order->metadata['session_id'])->toBe('session-cart-123')
                ->and($order->items)->toHaveCount(1)
                ->and($order->items->first()->purchasable_id)->toBe('01920000-0000-7000-8000-000000000719')
                ->and($order->items->first()->sku)->toBe('TEST-001');

            OwnerContext::withOwner(null, function () use ($order): void {
                expect($order->primaryAddress('billing'))->not->toBeNull();
            });
        });

        it('records net shipping without attributing waived shipping to tax', function (bool $lazy, bool $waive): void {
            config()->set('cart.performance.lazy_pipeline', $lazy);
            $cart = new Cart(new InMemoryStorage, 'cart-net-shipping');
            $cart->setMetadata('currency', 'MYR');
            $cart->add('01920000-0000-7000-8000-000000000719', 'Product', 10000, 1);
            $cart->addTax('tax', '600');
            $cart->addShipping('shipping', 1500);
            $cart->addCondition(ConditionPresets::shippingDiscount(50));

            if ($waive) {
                $cart->addCondition(ConditionPresets::freeShipping());
            }

            $customer = new class extends Model
            {
                public function getKey()
                {
                    return '01920000-0000-7000-8000-000000004701';
                }

                public function getMorphClass()
                {
                    return 'User';
                }
            };

            $order = OwnerContext::withOwner(null, fn (): Order => app(CreateOrderFromCart::class)->execute($cart, $customer));
            $shipping = $waive ? 0 : 750;

            expect($order->shipping_total)->toBe($shipping)
                ->and($order->tax_total)->toBe(600)
                ->and($order->grand_total)->toBe(10600 + $shipping);
        })->with([true, false])->with([true, false]);

        it('records exact cart and voucher discounts and per-unit line tax', function (string $type, bool $lazy): void {
            config()->set('cart.performance.lazy_pipeline', $lazy);
            $cart = new Cart(new InMemoryStorage, 'canonical-order-' . $type);
            $cart->setMetadata('currency', 'MYR');
            $cart->add('01920000-0000-7000-8000-000000000719', 'Product', 10000, 1);
            $cart->addCondition(new CartCondition('discount', $type, 'cart@cart_subtotal/aggregate', '-20%'));
            $cart->addCondition(new CartCondition('tax', 'tax', 'cart@tax/aggregate', '+10%'));
            $customer = new class extends Model
            {
                public function getKey()
                {
                    return '01920000-0000-7000-8000-000000004701';
                }

                public function getMorphClass()
                {
                    return 'User';
                }
            };
            $order = OwnerContext::withOwner(null, fn (): Order => app(CreateOrderFromCart::class)->execute($cart, $customer));

            expect($order->subtotal)->toBe(10000)
                ->and($order->discount_total)->toBe(2000)
                ->and($order->tax_total)->toBe(800)
                ->and($order->grand_total)->toBe(8800);

            $cart = new Cart(new InMemoryStorage, 'canonical-line-tax-' . $type);
            $cart->setMetadata('currency', 'MYR');
            $cart->add('01920000-0000-7000-8000-000000000720', 'Product', 1000, 3);
            $cart->addItemCondition('01920000-0000-7000-8000-000000000720', new CartCondition('tax', 'tax', 'items@tax/per-unit', '+100'));
            $order = OwnerContext::withOwner(null, fn (): Order => app(CreateOrderFromCart::class)->execute($cart, $customer));

            expect($order->tax_total)->toBe(300)
                ->and($order->items->first()->tax_amount)->toBe(300)
                ->and($order->grand_total)->toBe(3300);
        })->with(['discount', 'voucher'])->with([true, false]);

        it('rejects the former duck-typed cart payload', function (): void {
            $customer = new class extends Model {};

            expect(fn () => app(CreateOrderFromCart::class)->execute((object) [], $customer))
                ->toThrow(TypeError::class);
        });

        it('fails fast for createOrder when owner mode is enabled and no owner context exists', function (): void {
            config()->set('orders.owner.enabled', true);

            app()->instance(OwnerResolverInterface::class, new class implements OwnerResolverInterface
            {
                public function resolve(): ?RecordReference
                {
                    return null;
                }
            });

            $orderData = [
                'order_number' => 'ORD-SVC-NOCTX-' . Str::upper(Str::random(8)),
                'subtotal' => 10000,
                'grand_total' => 10000,
                'currency' => 'MYR',
            ];

            $items = [
                [
                    'name' => 'No Context Product',
                    'quantity' => 1,
                    'unit_price' => 10000,
                    'tax_amount' => 0,
                ],
            ];

            expect(fn () => app(CreateOrder::class)->execute($orderData, $items))
                ->toThrow(RuntimeException::class, 'Owner context is required');
        });

        it('fails fast for confirmPayment when owner mode is enabled and no owner context exists', function (): void {
            config()->set('orders.owner.enabled', false);

            Schema::dropIfExists('test_owners');
            Schema::create('test_owners', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->timestamps();
            });

            $ownerA = TestOwner::query()->create(['name' => 'Owner A']);

            $order = new Order([
                'order_number' => 'ORD-SVC-MUT-NOCTX-' . uniqid(),
                'status' => PendingPayment::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);
            $order->assignOwner($ownerA);
            $order->save();

            config()->set('orders.owner.enabled', true);

            app()->instance(OwnerResolverInterface::class, new class implements OwnerResolverInterface
            {
                public function resolve(): ?RecordReference
                {
                    return null;
                }
            });

            expect(fn () => app(RegisterOrderPayment::class)->execute($order, 'txn_mut_ctx_1', 'stripe', 10000))
                ->toThrow(RuntimeException::class, 'matching owner context is required');
        });

        it('fails fast for cancel when owner mode is enabled and owner context mismatches', function (): void {
            config()->set('orders.owner.enabled', false);

            Schema::dropIfExists('test_owners');
            Schema::create('test_owners', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->timestamps();
            });

            $ownerA = TestOwner::query()->create(['name' => 'Owner A']);
            $ownerB = TestOwner::query()->create(['name' => 'Owner B']);

            $order = new Order([
                'order_number' => 'ORD-SVC-MUT-XOWNER-' . uniqid(),
                'status' => PendingPayment::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);
            $order->assignOwner($ownerA);
            $order->save();

            config()->set('orders.owner.enabled', true);

            app()->instance(OwnerResolverInterface::class, new class($ownerB) implements OwnerResolverInterface
            {
                public function __construct(
                    private readonly ?Model $owner,
                ) {}

                public function resolve(): ?RecordReference
                {
                    return EloquentRecordReference::fromModel($this->owner);
                }
            });

            expect(fn () => (new OrderCanceled($order, 'Cross owner test'))->handle())
                ->toThrow(RuntimeException::class, 'Cross-owner mutation blocked');
        });
    });

    describe('Order Operations', function (): void {
        it('can cancel an order', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-CANCEL-' . uniqid(),
                'status' => PendingPayment::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $result = (new OrderCanceled($order, 'Customer request', '01920000-0000-7000-8000-000000004701'))->handle();

            expect($result)->toBe($order);
            expect($order->status)->toBeInstanceOf(Canceled::class);
            expect($order->cancellation_reason)->toBe('Customer request');
            expect($order->orderNotes)->toHaveCount(1);
        });

        it('can confirm payment for an order', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-PAY-CONFIRM-' . uniqid(),
                'status' => PendingPayment::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $result = app(RegisterOrderPayment::class)->execute($order, 'txn_123', 'stripe', 10000);

            expect($result)->toBe($order);
            expect($order->status)->toBeInstanceOf(Processing::class);
            expect($order->paid_at)->not->toBeNull();
            expect($order->payments)->toHaveCount(1);
        });

        it('can ship an order', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-SHIP-' . uniqid(),
                'status' => Processing::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $result = (new ShipmentCreated($order, 'J&T', 'JT123456789', 'ship_123'))->handle();

            expect($result)->toBe($order);
            expect($order->status)->toBeInstanceOf(Shipped::class);
            expect($order->shipped_at)->not->toBeNull();
        });

        it('can confirm delivery', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-DELIVER-' . uniqid(),
                'status' => Shipped::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $result = (new DeliveryConfirmed($order, ['delivered_by' => 'customer']))->handle();

            expect($result)->toBe($order);
            expect($order->status)->toBeInstanceOf(Delivered::class);
            expect($order->delivered_at)->not->toBeNull();
        });

        it('can process refund', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-REFUND-' . uniqid(),
                'status' => Returned::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 10000,
                'currency' => 'MYR',
                'status' => PaymentStatus::Completed,
                'paid_at' => now(),
            ]);

            $result = app(RegisterOrderRefund::class)->execute($order, 5000, 'ref_txn_123', 'Customer return');

            expect($result)->toBe($order);
            expect($order->status)->toBeInstanceOf(Returned::class);
            expect($order->refunds)->toHaveCount(1);
            expect($order->refunds->first()->amount)->toBe(5000);

            $result = app(RegisterOrderRefund::class)->execute($order, 5000, 'ref_txn_124', 'Customer return');

            expect($result)->toBe($order);
            expect($order->status)->toBeInstanceOf(Refunded::class);
            expect($order->refunds)->toHaveCount(2);
        });
    });
});

it('rejects draft mutations when the persisted order is no longer editable', function (): void {
    $order = Order::factory()->create(['status' => PendingPayment::class]);
    $stale = Order::query()->findOrFail($order->getKey());
    $order->status->transitionTo(Processing::class);

    expect(fn () => app(OrderAdministration::class)->addItem((string) $stale->getKey(), ['name' => 'Extra', 'unit_price' => 100]))
        ->toThrow(LogicException::class);
    expect(fn () => app(OrderAdministration::class)->addAddress((string) $stale->getKey(), [], 'shipping'))
        ->toThrow(LogicException::class);
    expect(fn () => app(OrderAdministration::class)->recalculateTotals((string) $stale->getKey()))
        ->toThrow(LogicException::class);
});
