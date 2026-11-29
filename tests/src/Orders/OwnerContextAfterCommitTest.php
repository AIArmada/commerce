<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Events\OrderCanceled as OrderCanceledEvent;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderCanceled;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Created;
use Illuminate\Support\Facades\Event;

it('restores the order owner for post-commit lifecycle events', function (): void {
    config()->set('orders.owner.enabled', true);
    config()->set('orders.owner.include_global', false);
    config()->set('orders.owner.auto_assign_on_create', true);

    $owner = User::factory()->create();

    $order = OwnerContext::withOwner($owner, fn (): Order => Order::factory()->create([
        'status' => Created::class,
    ]));

    $flush = captureAfterCommitHooks();
    $seen = [];

    Event::listen(OrderCanceledEvent::class, static function () use (&$seen): void {
        $seen[] = OwnerContext::resolve();
    });

    OwnerContext::withOwner($owner, fn (): Order => (new OrderCanceled($order->fresh(), 'Owner context test'))->handle());

    expect($seen)->toBeEmpty();

    $flush();

    expect($seen)->toHaveCount(1)
        ->and($seen[0])->not->toBeNull()
        ->and($seen[0]->is($owner))->toBeTrue();
});
