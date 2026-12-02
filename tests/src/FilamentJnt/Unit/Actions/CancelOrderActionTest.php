<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentJnt\FilamentJntTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentJnt\Actions\CancelOrderAction;
use AIArmada\Jnt\Enums\CancellationReason;
use AIArmada\Jnt\Features\Orders\Api\CancelStoredOrder;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Jnt\Services\JntExpressService;
use Illuminate\Support\Facades\Gate;

uses(FilamentJntTestCase::class);

it('is not visible for non-cancellable statuses', function (): void {
    $order = JntOrder::query()->create([
        'order_id' => 'ORD-1',
        'customer_code' => 'CUST',
        'status' => 'delivered',
    ]);

    $action = CancelOrderAction::make()->record($order);

    expect($action->isVisible())->toBeFalse();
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
    ]);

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
    ]);

    $order->refresh();

    expect($order->status)->toBe('cancelled');
    expect($captured['orderId'])->toBe('ORD-3');
    expect($captured['reason'])->toBe('Customer requested cancellation');
    expect($captured['trackingNumber'])->toBe('TRK-3');

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toBe('Order Cancelled');
});

it('does not cancel when a cancellation reason is missing', function (): void {
    /** @var User $user */
    $user = User::query()->create([
        'name' => 'User',
        'email' => 'user-missing-reason@example.test',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);
    Gate::before(static fn (mixed $actor, string $ability): ?bool => $ability === 'update' ? true : null);

    $order = JntOrder::query()->create([
        'order_id' => 'ORD-5',
        'customer_code' => 'CUST',
        'status' => 'in_transit',
    ]);

    $action = CancelOrderAction::make()->record($order);
    $handler = $action->getActionFunction();

    $handler($order, ['reason' => '', 'custom_reason' => null]);

    $order->refresh();
    expect($order->status)->not()->toBe('cancelled');

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toBe('Invalid Request');
});

it('does not cancel when Other is selected without details', function (): void {
    /** @var User $user */
    $user = User::query()->create([
        'name' => 'User',
        'email' => 'user-missing-details@example.test',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);
    Gate::before(static fn (mixed $actor, string $ability): ?bool => $ability === 'update' ? true : null);

    $order = JntOrder::query()->create([
        'order_id' => 'ORD-6',
        'customer_code' => 'CUST',
        'status' => 'in_transit',
    ]);

    $action = CancelOrderAction::make()->record($order);
    $handler = $action->getActionFunction();

    $handler($order, ['reason' => CancellationReason::OTHER->value, 'custom_reason' => '']);

    $order->refresh();
    expect($order->status)->not()->toBe('cancelled');

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toBe('Additional Details Required');
});

it('rejects tampered cancellation reasons that are not in the supported enum list', function (): void {
    /** @var User $user */
    $user = User::query()->create([
        'name' => 'User',
        'email' => 'user-invalid-reason@example.test',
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

    $order = JntOrder::query()->create([
        'order_id' => 'ORD-7',
        'customer_code' => 'CUST',
        'status' => 'in_transit',
    ]);

    $action = CancelOrderAction::make()->record($order);
    $handler = $action->getActionFunction();

    $handler($order, ['reason' => 'tampered-value', 'custom_reason' => null]);

    expect($called)->toBeFalse();

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toBe('Invalid Request');
});

it('rejects oversized custom cancellation details', function (): void {
    /** @var User $user */
    $user = User::query()->create([
        'name' => 'User',
        'email' => 'user-oversized-reason@example.test',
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

    $order = JntOrder::query()->create([
        'order_id' => 'ORD-8',
        'customer_code' => 'CUST',
        'status' => 'in_transit',
    ]);

    $action = CancelOrderAction::make()->record($order);
    $handler = $action->getActionFunction();

    $handler($order, [
        'reason' => CancellationReason::OTHER->value,
        'custom_reason' => str_repeat('x', 256),
    ]);

    expect($called)->toBeFalse();

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toBe('Invalid Request');
});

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
    ]);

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
    ]);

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

it('rejects non-string cancellation reason payloads', function (): void {
    $method = new ReflectionMethod(CancelOrderAction::class, 'validateCancellationRequest');

    expect($method->invoke(null, ['reason' => ['forged']]))->toBeNull()
        ->and($method->invoke(null, ['reason' => CancellationReason::OTHER->value, 'custom_reason' => ['forged']]))->toBeNull();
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
    ]);

    expect(collect(sent_filament_notifications())->last()['title'])->toBe('Not Authorized');
});
