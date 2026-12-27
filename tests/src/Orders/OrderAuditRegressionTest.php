<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Cart\Cart;
use AIArmada\Cart\Conditions\ConditionPresets;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Customers\Models\Customer;
use AIArmada\Orders\Contracts\OrderAdministration;
use AIArmada\Orders\Contracts\OrderPaymentConfirmation;
use AIArmada\Orders\EntryPoints\Listeners\AttributeCommissionOnFulfillment;
use AIArmada\Orders\Enums\OrderItemStatus;
use AIArmada\Orders\Enums\PaymentStatus;
use AIArmada\Orders\Enums\RefundStatus;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Features\Lifecycle\Actions\CreateOrder;
use AIArmada\Orders\Features\Lifecycle\Actions\CreateOrderFromCart;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderCanceled;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderReturned;
use AIArmada\Orders\Features\Payments\Actions\DeliverPaymentConfirmation;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderPayment;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderRefund;
use AIArmada\Orders\Health\OrderProcessingCheck;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Notifications\PaymentConfirmationNotification;
use AIArmada\Orders\Policies\OrderItemPolicy;
use AIArmada\Orders\Policies\OrderNotePolicy;
use AIArmada\Orders\Policies\OrderPolicy;
use AIArmada\Orders\States\Completed;
use AIArmada\Orders\States\Created;
use AIArmada\Orders\States\Delivered;
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Orders\States\Processing;
use AIArmada\Orders\States\Refunded;
use AIArmada\Orders\States\Shipped;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Cart\InMemoryStorage;

final class OrderAuditGlobalCustomer extends Customer
{
    protected static bool $ownerScopeIncludeGlobal = true;
}

function auditOrdersMake(int $grandTotal = 10000, string $status = PendingPayment::class): Order
{
    return Order::create([
        'order_number' => 'ORD-AUDIT-' . uniqid(),
        'status' => $status,
        'currency' => 'MYR',
        'subtotal' => $grandTotal,
        'grand_total' => $grandTotal,
    ])->refresh();
}

it('recovers a failed cancellation reservation on retry', function (): void {
    config(['orders.owner.enabled' => false, 'orders.owner.auto_assign_on_create' => false]);
    $order = auditOrdersMake();

    app(RegisterOrderPayment::class)->execute($order, 'audit-cancel-pay', 'stripe', 10000);
    $order->refresh();

    (new OrderCanceled($order, 'Audit cancel'))->handle();
    $order->refresh();

    $reservation = $order->refunds()->where('status', RefundStatus::Pending->value)->sole();
    $action = app(RegisterOrderRefund::class);
    $action->failPending($reservation, 'Gateway declined');
    $order->refresh();

    expect($order->getTotalPendingRefunded())->toBe(0)
        ->and($order->getRemainingRefundable())->toBe(10000);

    $replacement = $action->createCancellationReservations($order, 'Retry cancellation');

    expect($replacement)->toHaveCount(1)
        ->and($replacement[0]->isPending())->toBeTrue()
        ->and($replacement[0]->amount)->toBe(10000)
        ->and($replacement[0]->allocation_key)->toStartWith('cancel:' . $order->getKey() . ':')
        ->and($order->refresh()->getTotalPendingRefunded())->toBe(10000);

    $action->completePending($replacement[0], 'audit-cancel-provider');
    $order->refresh();

    expect($order->status)->toBeInstanceOf(Refunded::class);
});

it('preserves cart fees and surcharges through order creation and recalculation', function (): void {
    config(['orders.owner.enabled' => false, 'orders.owner.auto_assign_on_create' => false]);
    $cart = new Cart(new InMemoryStorage, 'audit-fee-cart');
    $cart->setMetadata('currency', 'MYR');
    $cart->add('01920000-0000-7000-8000-00000000a001', 'Fee Item', 10000, 1);
    $cart->addCondition(ConditionPresets::serviceFee(500));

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

    $order = OwnerContext::withOwner(null, fn (): Order => app(CreateOrderFromCart::class)->execute($cart, $customer));

    expect($order->subtotal)->toBe(10000)
        ->and($order->fee_total)->toBe(500)
        ->and($order->grand_total)->toBe(10500)
        ->and($order->subtotal - $order->discount_total + $order->fee_total + $order->tax_total + $order->shipping_total)
        ->toBe($order->grand_total);

    app(OrderAdministration::class)->recalculateTotals((string) $order->getKey());

    expect($order->refresh()->fee_total)->toBe(500)
        ->and($order->grand_total)->toBe(10500);

    expect(fn () => app(CreateOrder::class)->execute([
        'currency' => 'MYR',
        'subtotal' => 1000,
        'fee_total' => -1,
        'grand_total' => 999,
    ], [['name' => 'Item', 'unit_price' => 1000]]))->toThrow(InvalidArgumentException::class, 'fee_total cannot be negative');
});

it('enforces owner boundaries and editability on order relation policies', function (): void {
    config([
        'orders.owner.enabled' => true,
        'orders.owner.include_global' => false,
        'orders.owner.auto_assign_on_create' => true,
    ]);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $user = Mockery::mock(Authenticatable::class);
    $user->shouldReceive('can')->with('order.view')->andReturn(true);
    $user->shouldReceive('can')->with('order.update')->andReturn(true);
    $user->shouldReceive('can')->with('order.create')->andReturn(true);

    [$order, $item, $note] = OwnerContext::withOwner($owner, function (): array {
        $order = Order::create([
            'order_number' => 'ORD-AUDIT-POLICY-' . uniqid(),
            'status' => Created::class,
            'currency' => 'MYR',
            'subtotal' => 5000,
            'grand_total' => 5000,
        ]);
        $item = $order->items()->create(['name' => 'Policy Item', 'quantity' => 1, 'unit_price' => 5000]);
        $note = $order->orderNotes()->create(['content' => 'Policy note', 'visibility' => 'internal']);

        return [$order, $item, $note];
    });

    $itemPolicy = new OrderItemPolicy;
    $notePolicy = new OrderNotePolicy;

    OwnerContext::withOwner($other, function () use ($itemPolicy, $notePolicy, $user, $item, $note): void {
        expect($itemPolicy->view($user, $item))->toBeFalse()
            ->and($itemPolicy->update($user, $item))->toBeFalse()
            ->and($itemPolicy->delete($user, $item))->toBeFalse()
            ->and($notePolicy->view($user, $note))->toBeFalse()
            ->and($notePolicy->update($user, $note))->toBeFalse()
            ->and($notePolicy->delete($user, $note))->toBeFalse();
    });

    OwnerContext::withOwner($owner, function () use ($itemPolicy, $notePolicy, $user, $order, $item, $note): void {
        expect($itemPolicy->view($user, $item))->toBeTrue()
            ->and($itemPolicy->update($user, $item))->toBeTrue()
            ->and($notePolicy->update($user, $note))->toBeTrue();

        $order->status->transitionTo(Processing::class);
        $order->save();

        expect($itemPolicy->update($user, $item->fresh()))->toBeFalse()
            ->and($notePolicy->update($user, $note))->toBeFalse();
    });

    Mockery::close();
});

it('assigns the current owner when order auto-assignment is disabled', function (): void {
    config([
        'orders.owner.enabled' => true,
        'orders.owner.include_global' => false,
        'orders.owner.auto_assign_on_create' => false,
    ]);
    $owner = User::factory()->create();

    $order = OwnerContext::withOwner($owner, fn (): Order => app(CreateOrder::class)->execute([
        'currency' => 'MYR',
        'subtotal' => 5000,
        'grand_total' => 5000,
    ], [['name' => 'Owned Item', 'unit_price' => 5000]]));

    $item = $order->items()->withoutOwnerScope()->sole();

    expect($order->owner_type)->toBe($owner->getMorphClass())
        ->and((string) $order->owner_id)->toBe((string) $owner->getKey())
        ->and($item->owner_type)->toBe($owner->getMorphClass())
        ->and((string) $item->owner_id)->toBe((string) $owner->getKey());
});

it('protects fulfilled free orders from non-forced deletion', function (): void {
    config(['orders.owner.enabled' => false, 'orders.owner.auto_assign_on_create' => false]);
    $order = Order::create([
        'order_number' => 'ORD-AUDIT-FREE-' . uniqid(),
        'status' => Processing::class,
        'currency' => 'MYR',
        'subtotal' => 0,
        'grand_total' => 0,
    ]);

    expect(fn (): ?bool => $order->delete())->toThrow(LogicException::class);

    expect($order->fresh())->not->toBeNull()
        ->and($order->delete(force: true))->toBeTrue();
});

it('aligns order delete policy with draft deletion retention', function (): void {
    config(['orders.owner.enabled' => false]);
    $user = Mockery::mock(Authenticatable::class);
    $user->shouldReceive('can')->with('order.delete')->andReturn(true);
    $policy = new OrderPolicy;

    $paid = Order::create([
        'order_number' => 'ORD-AUDIT-DEL-PAID-' . uniqid(),
        'status' => Created::class,
        'currency' => 'MYR',
        'subtotal' => 1000,
        'grand_total' => 1000,
        'paid_at' => now(),
    ]);
    $final = Order::create([
        'order_number' => 'ORD-AUDIT-DEL-FINAL-' . uniqid(),
        'status' => Completed::class,
        'currency' => 'MYR',
        'subtotal' => 1000,
        'grand_total' => 1000,
    ]);

    expect($policy->delete($user, $paid))->toBeFalse()
        ->and($policy->delete($user, $final))->toBeFalse();

    Mockery::close();
});

it('restricts include-global order access to read-only policies', function (): void {
    config([
        'orders.owner.enabled' => true,
        'orders.owner.include_global' => true,
        'orders.owner.auto_assign_on_create' => false,
    ]);
    $owner = User::factory()->create();
    $globalOrder = OwnerContext::withOwner(null, fn (): Order => Order::create([
        'order_number' => 'ORD-AUDIT-GLOBAL-' . uniqid(),
        'status' => Created::class,
        'currency' => 'MYR',
        'subtotal' => 1000,
        'grand_total' => 1000,
    ]));
    $user = Mockery::mock(Authenticatable::class);
    $user->shouldReceive('can')->with('order.view')->andReturn(true);
    $user->shouldReceive('can')->with('order.update')->andReturn(true);
    $user->shouldReceive('can')->with('order.delete')->andReturn(true);
    $policy = new OrderPolicy;

    OwnerContext::withOwner($owner, function () use ($policy, $user, $globalOrder): void {
        expect($policy->view($user, $globalOrder))->toBeTrue()
            ->and($policy->update($user, $globalOrder))->toBeFalse()
            ->and($policy->delete($user, $globalOrder))->toBeFalse();
    });

    Mockery::close();
});

it('updates order item status and timestamps on cancellation and return', function (): void {
    config(['orders.owner.enabled' => false, 'orders.owner.auto_assign_on_create' => false]);
    $cancelledOrder = auditOrdersMake(5000, Processing::class);
    $cancelledItem = $cancelledOrder->items()->create(['name' => 'Cancel Item', 'quantity' => 1, 'unit_price' => 5000]);
    (new OrderCanceled($cancelledOrder, 'Audit cancel'))->handle();

    expect($cancelledItem->fresh()->status)->toBe(OrderItemStatus::Canceled)
        ->and($cancelledItem->fresh()->canceled_at)->not->toBeNull();

    $returnedOrder = auditOrdersMake(5000, Delivered::class);
    $returnedItem = $returnedOrder->items()->create(['name' => 'Return Item', 'quantity' => 1, 'unit_price' => 5000]);
    (new OrderReturned($returnedOrder, 'Audit return'))->handle();

    expect($returnedItem->fresh()->status)->toBe(OrderItemStatus::Returned)
        ->and($returnedItem->fresh()->returned_at)->not->toBeNull();
});

it('enforces a single order accounting currency on order items', function (): void {
    config(['orders.owner.enabled' => false, 'orders.owner.auto_assign_on_create' => false]);
    $order = Order::create([
        'order_number' => 'ORD-AUDIT-CUR-' . uniqid(),
        'status' => Created::class,
        'currency' => 'USD',
        'subtotal' => 1000,
        'grand_total' => 1000,
    ]);

    $item = $order->items()->create(['name' => 'Default Currency', 'quantity' => 1, 'unit_price' => 1000]);
    expect($item->currency)->toBe('USD')
        ->and(fn () => $order->items()->create(['name' => 'Wrong Currency', 'quantity' => 1, 'unit_price' => 1000, 'currency' => 'MYR']))
        ->toThrow(InvalidArgumentException::class, 'currency must match')
        ->and(fn () => $item->update(['currency' => 'MYR']))
        ->toThrow(InvalidArgumentException::class, 'currency must match');
});

it('attributes commission on fulfilled free orders', function (): void {
    config(['orders.owner.enabled' => false, 'orders.integrations.affiliates.enabled' => true]);
    $order = auditOrdersMake(0, Processing::class);
    Event::fake([CommissionAttributionRequired::class]);

    app(AttributeCommissionOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'free-audit', 'free')
    );

    Event::assertDispatched(CommissionAttributionRequired::class);
    expect($order->fresh()->commission_attributed_at)->not->toBeNull();
});

it('keeps order note authors immutable and owner-validated on update', function (): void {
    config([
        'orders.owner.enabled' => true,
        'orders.owner.include_global' => false,
        'orders.owner.auto_assign_on_create' => true,
        'auth.providers.users.model' => Order::class,
    ]);
    $owner = User::factory()->create();
    $other = User::factory()->create();

    [$author, $secondAuthor, $foreignAuthor, $note] = OwnerContext::withOwner($owner, function () use ($other): array {
        $author = Order::factory()->create();
        $secondAuthor = Order::factory()->create();
        $foreignAuthor = OwnerContext::withOwner($other, fn (): Order => Order::factory()->create());
        $order = Order::factory()->create();
        $note = $order->orderNotes()->create([
            'user_id' => $author->getKey(),
            'content' => 'Authored note',
            'visibility' => 'internal',
        ]);

        return [$author, $secondAuthor, $foreignAuthor, $note];
    });

    OwnerContext::withOwner($owner, function () use ($foreignAuthor, $secondAuthor, $note): void {
        $note->user_id = $foreignAuthor->getKey();
        expect(fn (): bool => $note->save())->toThrow(AuthorizationException::class);

        $note->user_id = $secondAuthor->getKey();
        expect(fn (): bool => $note->save())->toThrow(InvalidArgumentException::class, 'author cannot be changed');
    });
});

it('resolves custom customer owner configurations when creating orders from cart', function (): void {
    config([
        'orders.owner.enabled' => true,
        'orders.owner.auto_assign_on_create' => true,
        'customers.owner.enabled' => true,
        'customers.owner.include_global' => false,
    ]);
    $owner = User::factory()->create();
    $customer = OwnerContext::withOwner(null, fn (): OrderAuditGlobalCustomer => OrderAuditGlobalCustomer::create([
        'first_name' => 'Global',
        'last_name' => 'Customer',
    ]));

    $cart = new Cart(new InMemoryStorage, 'audit-customer-cart-' . uniqid());
    $cart->setMetadata('currency', 'MYR');
    $cart->add('01920000-0000-7000-8000-00000000a002', 'Item', 1000, 1);

    $order = OwnerContext::withOwner($owner, fn (): Order => app(CreateOrderFromCart::class)->execute($cart, $customer));

    expect($order->customer_id)->toBe($customer->getKey());
});

it('settles existing pending and failed payment identities through confirmation', function (): void {
    config(['orders.owner.enabled' => false, 'orders.owner.auto_assign_on_create' => false]);
    $confirmation = app(OrderPaymentConfirmation::class);

    foreach ([PaymentStatus::Pending, PaymentStatus::Failed] as $status) {
        $order = auditOrdersMake();
        $payment = $order->payments()->create([
            'gateway' => 'manual',
            'transaction_id' => 'audit-existing-' . $status->value,
            'amount' => 10000,
            'currency' => 'MYR',
            'status' => $status,
            'failed_at' => $status === PaymentStatus::Failed ? now() : null,
        ]);

        $confirmation->settleOutstanding((string) $order->getKey(), (string) $payment->transaction_id, 'manual');
        $confirmation->settleOutstanding((string) $order->getKey(), (string) $payment->transaction_id, 'manual');

        $order->refresh();
        $payment->refresh();

        expect($payment->status)->toBe(PaymentStatus::Completed)
            ->and($payment->failed_at)->toBeNull()
            ->and($order->status)->toBeInstanceOf(Processing::class)
            ->and($order->paid_at)->not->toBeNull()
            ->and($order->payments()->count())->toBe(1);
    }
});

it('deduplicates payment confirmation delivery per gateway', function (): void {
    config(['orders.owner.enabled' => false]);
    Cache::flush();
    Notification::fake();

    $order = OwnerContext::withOwner(null, function (): Order {
        $order = Order::factory()->paid()->create();
        $address = Address::create([
            'line1' => '1 Audit Street',
            'city' => 'KL',
            'postcode' => '50000',
            'country_code' => 'MY',
            'metadata' => [
                Order::ADDRESS_CONTACT_METADATA_KEY => [
                    'first_name' => 'Audit',
                    'last_name' => 'Customer',
                    'email' => 'audit@example.com',
                ],
            ],
        ]);
        $order->attachAddress($address, type: 'billing', isPrimary: true);

        return $order;
    });

    $delivery = app(DeliverPaymentConfirmation::class);
    $delivery->deliver((string) $order->getKey(), null, null, 'shared-txn', 'stripe');
    $delivery->deliver((string) $order->getKey(), null, null, 'shared-txn', 'chip');
    $delivery->deliver((string) $order->getKey(), null, null, 'shared-txn', 'stripe');

    Notification::assertSentOnDemandTimes(PaymentConfirmationNotification::class, 2);
});

it('allows shipped package refunds through the order refund policy', function (): void {
    config(['orders.owner.enabled' => false]);
    $user = Mockery::mock(Authenticatable::class);
    $user->shouldReceive('can')->with('order.refund')->andReturnTrue();
    $order = Order::create([
        'order_number' => 'ORD-AUDIT-SHIP-REF-' . uniqid(),
        'status' => Shipped::class,
        'currency' => 'MYR',
        'subtotal' => 5000,
        'grand_total' => 5000,
    ]);

    expect((new OrderPolicy)->refund($user, $order))->toBeTrue();

    Mockery::close();
});

it('uses a sargable range for the processing health check today count', function (): void {
    config(['orders.owner.enabled' => false]);
    $order = Order::create([
        'order_number' => 'ORD-AUDIT-HEALTH-' . uniqid(),
        'status' => Processing::class,
        'currency' => 'MYR',
        'subtotal' => 1000,
        'grand_total' => 1000,
    ]);
    $order->forceFill(['created_at' => now()])->saveQuietly();

    DB::flushQueryLog();
    DB::enableQueryLog();
    (new OrderProcessingCheck)->run();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    $todayQuery = $queries->first(fn (string $query): bool => str_contains($query, '"orders"')
        && str_contains($query, 'count(*)')
        && str_contains($query, '"created_at" >='));

    expect($todayQuery)->not->toBeNull()
        ->and($todayQuery)->toContain('"created_at" >=');
});
