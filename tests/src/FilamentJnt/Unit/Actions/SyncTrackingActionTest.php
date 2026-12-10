<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentJnt\FilamentJntTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentJnt\Actions\SyncTrackingAction;
use AIArmada\Jnt\Features\Orders\Actions\SyncOrderTracking;
use AIArmada\Jnt\Features\Orders\Api\OrdersApi;
use AIArmada\Jnt\Features\Orders\Api\SyncStoredTracking;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use Illuminate\Support\Facades\Gate;

uses(FilamentJntTestCase::class);

it('is only visible when the order has a tracking number', function (): void {
    /** @var User $user */
    $user = User::query()->create([
        'name' => 'User',
        'email' => 'visibility@example.test',
        'password' => bcrypt('password'),
    ]);
    $this->actingAs($user);
    $order = JntOrder::query()->create([
        'order_id' => 'ORD-10',
        'customer_code' => 'CUST',
        'tracking_number' => null,
    ]);

    expect(SyncTrackingAction::make()->record($order)->isVisible())->toBeFalse();

    $order->update(['tracking_number' => 'TRK-10']);
    $order->refresh();

    expect(SyncTrackingAction::make()->record($order)->isVisible())->toBeFalse();

    Gate::before(fn (mixed $authenticatedUser, string $ability): ?bool => $ability === 'update' ? true : null);

    expect(SyncTrackingAction::make()->record($order)->isVisible())->toBeTrue();
});

it('shows an authentication required notification when unauthenticated', function (): void {
    $service = Mockery::mock(SyncStoredTracking::class);
    $service->shouldNotReceive('execute');
    app()->instance(SyncStoredTracking::class, $service);

    $order = JntOrder::query()->create([
        'order_id' => 'ORD-11',
        'customer_code' => 'CUST',
        'tracking_number' => 'TRK-11',
    ]);

    $action = SyncTrackingAction::make()->record($order);
    $handler = $action->getActionFunction();

    $handler($order, app(SyncStoredTracking::class), app(OrdersApi::class));

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toBe('Authentication Required');
});

it('syncs tracking and shows a success notification when authenticated', function (): void {
    /** @var User $user */
    $user = User::query()->create([
        'name' => 'User',
        'email' => 'user3@example.test',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);
    Gate::define('update', static fn (): bool => true);

    $order = JntOrder::query()->create([
        'order_id' => 'ORD-12',
        'customer_code' => 'CUST',
        'tracking_number' => 'TRK-12',
    ]);

    $service = Mockery::mock(SyncStoredTracking::class);
    $service->shouldReceive('execute')->once()->with((string) $order->getKey());
    app()->instance(SyncStoredTracking::class, $service);

    $action = SyncTrackingAction::make()->record($order);
    $handler = $action->getActionFunction();

    $handler($order, app(SyncStoredTracking::class), app(OrdersApi::class));

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toBe('Tracking Synced');
});

it('handles sync failures and shows a failure notification', function (): void {
    /** @var User $user */
    $user = User::query()->create([
        'name' => 'User',
        'email' => 'user4@example.test',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);
    Gate::define('update', static fn (): bool => true);

    app()->bind(SyncStoredTracking::class, fn () => new class implements SyncStoredTracking
    {
        public function execute(string $orderId): void
        {
            throw new RuntimeException('fail');
        }
    });

    $order = JntOrder::query()->create([
        'order_id' => 'ORD-13',
        'customer_code' => 'CUST',
        'tracking_number' => 'TRK-13',
    ]);

    $action = SyncTrackingAction::make()->record($order);
    $handler = $action->getActionFunction();

    $handler($order, app(SyncStoredTracking::class), app(OrdersApi::class));

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toBe('Sync Failed');
});

it('blocks syncing global rows without explicit global context', function (): void {
    config()->set('jnt.owner.enabled', true);
    config()->set('jnt.owner.include_global', true);

    /** @var User $user */
    $user = User::query()->create([
        'name' => 'User',
        'email' => 'user-global-sync@example.test',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);
    Gate::define('update', static fn (): bool => true);

    $called = false;

    app()->bind(SyncStoredTracking::class, function () use (&$called) {
        return new class($called) implements SyncStoredTracking
        {
            public function __construct(private bool &$called) {}

            public function execute(string $orderId): void
            {
                $this->called = true;
            }
        };
    });

    $order = OwnerContext::withOwner(null, fn () => JntOrder::query()->create([
        'order_id' => 'ORD-14',
        'customer_code' => 'CUST',
        'tracking_number' => 'TRK-14',
    ]));

    $action = SyncTrackingAction::make()->record($order);
    $handler = $action->getActionFunction();

    $handler($order, app(SyncStoredTracking::class), app(OrdersApi::class));

    expect($called)->toBeFalse();

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toBe('Not Authorized');
});

it('rejects synchronization without a tracking number at the domain boundary', function (): void {
    $order = JntOrder::query()->create([
        'order_id' => 'ORD-DOMAIN-NO-TRACKING',
        'customer_code' => 'CUST',
        'tracking_number' => null,
    ]);

    app()->bind(SyncOrderTracking::class, static function (): never {
        throw new LogicException('Tracking synchronization must not resolve without a tracking number.');
    });

    expect(fn () => app(SyncStoredTracking::class)->execute($order->id))
        ->toThrow(DomainException::class);
});

it('denies direct tracking action execution when the panel user lacks permission', function (): void {
    $this->actingAs(User::factory()->create());
    Gate::before(static fn (): bool => false);

    $order = JntOrder::query()->create([
        'order_id' => 'ORD-DENIED-SYNC',
        'customer_code' => 'CUST',
        'tracking_number' => 'TRK-DENIED',
    ]);
    $service = Mockery::mock(SyncStoredTracking::class);
    $service->shouldNotReceive('execute');
    app()->instance(SyncStoredTracking::class, $service);

    (SyncTrackingAction::make()->record($order)->getActionFunction())($order, $service, app(OrdersApi::class));

    expect(collect(sent_filament_notifications())->last()['title'])->toBe('Not Authorized');
});
