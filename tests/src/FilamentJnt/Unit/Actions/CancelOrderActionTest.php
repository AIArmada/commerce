<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentJnt\FilamentJntTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentJnt\Actions\CancelOrderAction;
use AIArmada\Jnt\Enums\CancellationReason;
use AIArmada\Jnt\Features\Orders\Api\CancelStoredOrder;
use AIArmada\Jnt\Features\Orders\Api\OrdersApi;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Jnt\Services\JntExpressService;
use Illuminate\Support\Facades\Gate;

uses(FilamentJntTestCase::class);

it('is not visible for non-cancellable statuses even for an authorized user', function (): void {
    $this->actingAs(User::factory()->create());
    Gate::before(static fn (mixed $actor, string $ability): ?bool => $ability === 'update' ? true : null);

    $order = JntOrder::query()->create([
        'order_id' => 'ORD-1',
        'customer_code' => 'CUST',
        'status' => 'delivered',
    ]);

    $action = CancelOrderAction::make()->record($order);

    expect($action->isVisible())->toBeFalse();

    $order->update(['status' => 'in_transit']);

    expect(CancelOrderAction::make()->record($order)->isVisible())->toBeTrue();
});

it('shows an authentication required notification when unauthenticated', function (): void {
    $order = JntOrder::query()->create([
        'order_id' => 'ORD-2',
        'customer_code' => 'CUST',
        'status' => 'in_transit',
    ]);

    $action = CancelOrderAction::make()->record($order);
    $handler = $action->getActionFunction();

    expect($handler)->not()->toBeNull();

    $handler($order, [
        'reason' => CancellationReason::SYSTEM_ERROR->value,
        'custom_reason' => null,
    ], app(CancelStoredOrder::class), app(OrdersApi::class));

    $order->refresh();
    expect($order->status)->not()->toBe('cancelled');

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toBe('Authentication Required');
});

it('cancels an order and updates the record when authenticated', function (): void {
    /** @var User $user */
    $user = User::query()->create([
        'name' => 'User',
        'email' => 'user@example.test',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);
    Gate::before(static fn (mixed $actor, string $ability): ?bool => $ability === 'update' ? true : null);

    $captured = [];

    app()->bind(JntExpressService::class, function () use (&$captured) {
        return new class($captured)
        {
            /**
             * @param  array<string, mixed>  $captured
             */
            public function __construct(private array &$captured) {}

            public function cancelOrder(string $orderId, string $reason, ?string $trackingNumber = null): array
            {
                $this->captured = compact('orderId', 'reason', 'trackingNumber');

                return ['code' => '1'];
            }
        };
    });

    $order = JntOrder::query()->create([
        'order_id' => 'ORD-3',
        'tracking_number' => 'TRK-3',
        'customer_code' => 'CUST',
        'status' => 'in_transit',
    ]);

    $action = CancelOrderAction::make()->record($order);
    $handler = $action->getActionFunction();

    $handler($order, [
        'reason' => CancellationReason::OTHER->value,
        'custom_reason' => 'Customer requested cancellation',
    ], app(CancelStoredOrder::class), app(OrdersApi::class));

    $order->refresh();

    expect($order->status)->toBe('cancelled');
    expect($captured['orderId'])->toBe('ORD-3');
    expect($captured['reason'])->toBe('Customer requested cancellation');
    expect($captured['trackingNumber'])->toBe('TRK-3');

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toBe('Order Cancelled');
});

it('rejects invalid cancellation requests before calling the domain action', function (array $data, string $notification): void {
    $this->actingAs(User::factory()->create());
    Gate::before(static fn (mixed $actor, string $ability): ?bool => $ability === 'update' ? true : null);

    $service = Mockery::mock(CancelStoredOrder::class);
    $service->shouldNotReceive('execute');
    app()->instance(CancelStoredOrder::class, $service);

    $order = JntOrder::query()->create([
        'order_id' => 'ORD-INVALID-REASON',
        'customer_code' => 'CUST',
        'status' => 'in_transit',
    ]);

    (CancelOrderAction::make()->record($order)->getActionFunction())($order, $data, $service, app(OrdersApi::class));

    expect($order->refresh()->status)->toBe('in_transit')
        ->and(collect(sent_filament_notifications())->last()['title'])->toBe($notification);
})->with([
    'missing reason' => [['reason' => '', 'custom_reason' => null], 'Invalid Request'],
    'other without details' => [['reason' => CancellationReason::OTHER->value, 'custom_reason' => ''], 'Additional Details Required'],
    'unknown reason' => [['reason' => 'tampered-value', 'custom_reason' => null], 'Invalid Request'],
    'oversized details' => [['reason' => CancellationReason::OTHER->value, 'custom_reason' => str_repeat('x', 256)], 'Invalid Request'],
    'non-string reason' => [['reason' => ['forged']], 'Invalid Request'],
    'non-string details' => [['reason' => CancellationReason::OTHER->value, 'custom_reason' => ['forged']], 'Additional Details Required'],
]);

it('handles service exceptions and shows a failure notification', function (): void {
    /** @var User $user */
    $user = User::query()->create([
        'name' => 'User',
        'email' => 'user2@example.test',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);
    Gate::before(static fn (mixed $actor, string $ability): ?bool => $ability === 'update' ? true : null);

    app()->bind(JntExpressService::class, fn () => new class
    {
        public function cancelOrder(string $orderId, string $reason, ?string $trackingNumber = null): void
        {
            throw new RuntimeException('fail');
        }
    });

    $order = JntOrder::query()->create([
        'order_id' => 'ORD-4',
        'customer_code' => 'CUST',
        'status' => 'in_transit',
    ]);

    $action = CancelOrderAction::make()->record($order);
    $handler = $action->getActionFunction();

    $handler($order, [
        'reason' => CancellationReason::SYSTEM_ERROR->value,
        'custom_reason' => null,
    ], app(CancelStoredOrder::class), app(OrdersApi::class));

    $order->refresh();
    expect($order->status)->not()->toBe('cancelled');

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toBe('Cancellation Failed');
});

it('blocks cancelling global rows without explicit global context', function (): void {
    config()->set('jnt.owner.enabled', true);
    config()->set('jnt.owner.include_global', true);

    /** @var User $user */
    $user = User::query()->create([
        'name' => 'User',
        'email' => 'user-global-cancel@example.test',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);
    Gate::before(static fn (mixed $actor, string $ability): ?bool => $ability === 'update' ? true : null);

    $called = false;

    app()->bind(JntExpressService::class, function () use (&$called) {
        return new class($called)
        {
            public function __construct(private bool &$called) {}

            public function cancelOrder(string $orderId, string $reason, ?string $trackingNumber = null): void
            {
                $this->called = true;
            }
        };
    });

    $order = OwnerContext::withOwner(null, fn () => JntOrder::query()->create([
        'order_id' => 'ORD-15',
        'customer_code' => 'CUST',
        'status' => 'in_transit',
    ]));

    $action = CancelOrderAction::make()->record($order);
    $handler = $action->getActionFunction();

    $handler($order, [
        'reason' => CancellationReason::SYSTEM_ERROR->value,
        'custom_reason' => null,
    ], app(CancelStoredOrder::class), app(OrdersApi::class));

    expect($called)->toBeFalse();

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toBe('Not Authorized');
});

it('rejects cancellation of a delivered order at the domain boundary', function (): void {
    $order = JntOrder::query()->create([
        'order_id' => 'ORD-DOMAIN-TERMINAL',
        'customer_code' => 'CUST',
        'status' => 'delivered',
    ]);

    $service = Mockery::mock(JntExpressService::class);
    $service->shouldNotReceive('cancelOrder');
    app()->instance(JntExpressService::class, $service);

    expect(fn () => app(CancelStoredOrder::class)->execute($order->id, 'Customer request'))
        ->toThrow(DomainException::class);
    expect($order->refresh()->status)->toBe('delivered');
});

it('denies direct cancellation execution to a panel user without update permission', function (): void {
    $this->actingAs(User::factory()->create());
    Gate::before(static fn (): bool => false);
    $order = JntOrder::query()->create([
        'order_id' => 'ORD-CANCEL-DENIED',
        'customer_code' => 'CUST',
        'status' => 'in_transit',
    ]);
    $service = Mockery::mock(CancelStoredOrder::class);
    $service->shouldNotReceive('execute');
    app()->instance(CancelStoredOrder::class, $service);

    (CancelOrderAction::make()->record($order)->getActionFunction())($order, [
        'reason' => CancellationReason::SYSTEM_ERROR->value,
    ], $service, app(OrdersApi::class));

    expect(collect(sent_filament_notifications())->last()['title'])->toBe('Not Authorized');
});
