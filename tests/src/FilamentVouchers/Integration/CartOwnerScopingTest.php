<?php

declare(strict_types=1);

use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot as Cart;
use AIArmada\Cart\Runtime\CartInstanceManager;
use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentVouchers\Integrations\FilamentCartBridge;
use AIArmada\FilamentVouchers\Support\CartSnapshotAccess;
use AIArmada\Vouchers\Exceptions\VoucherException;
use Illuminate\Database\Eloquent\Model;

uses(FilamentTestCase::class);

final class TestOwnerResolverForFilamentCartBridge implements OwnerResolverInterface
{
    public function __construct(private readonly ?Model $owner) {}

    public function resolve(): ?RecordReference
    {
        return EloquentRecordReference::fromModel($this->owner);
    }
}

it('does not resolve cart urls across tenants when vouchers owner scoping is enabled', function (): void {
    config()->set('vouchers.owner.enabled', true);
    config()->set('vouchers.owner.include_global', false);

    config()->set('filament-cart.owner.enabled', false);
    config()->set('cart.owner.enabled', true);

    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Owner B',
        'email' => 'owner-b@example.com',
        'password' => 'secret',
    ]);

    app()->bind(OwnerResolverInterface::class, fn (): OwnerResolverInterface => new TestOwnerResolverForFilamentCartBridge($ownerA));

    OwnerContext::withOwner($ownerA, fn (): mixed => Cart::query()->create([
        'identifier' => 'shared-identifier',
        'instance' => 'default',
        'currency' => 'USD',
    ]));

    OwnerContext::withOwner($ownerB, fn (): mixed => Cart::query()->create([
        'identifier' => 'shared-identifier',
        'instance' => 'default',
        'currency' => 'USD',
    ]));

    OwnerContext::withOwner($ownerB, fn (): mixed => Cart::query()->create([
        'identifier' => 'owner-b-only',
        'instance' => 'default',
        'currency' => 'USD',
    ]));

    $bridge = new FilamentCartBridge;

    if ($bridge->isAvailable()) {
        expect($bridge->resolveCartUrl('shared-identifier'))->toBeString();
    }

    expect($bridge->resolveCartUrl('owner-b-only'))->toBeNull();
});

it('blocks bridge cart operations across tenants even when a cart model is passed directly', function (): void {
    config()->set('vouchers.owner.enabled', true);
    config()->set('vouchers.owner.include_global', false);
    config()->set('filament-cart.owner.enabled', false);
    config()->set('cart.owner.enabled', true);

    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a-bridge-guard@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Owner B',
        'email' => 'owner-b-bridge-guard@example.com',
        'password' => 'secret',
    ]);

    app()->bind(OwnerResolverInterface::class, fn (): OwnerResolverInterface => new TestOwnerResolverForFilamentCartBridge($ownerA));

    $cartOwnedByB = OwnerContext::withOwner($ownerB, fn (): mixed => Cart::query()->create([
        'identifier' => 'owner-b-direct-cart',
        'instance' => 'default',
        'currency' => 'USD',
    ]));

    $bridge = new FilamentCartBridge;

    if (! $bridge->isAvailable()) {
        test()->markTestSkipped('Filament cart integration is not available in this environment.');
    }

    $manager = Mockery::mock(CartInstanceManager::class);
    $manager->shouldNotReceive('resolveForSnapshot');
    app()->instance(CartInstanceManager::class, $manager);

    expect($bridge->getCartInstance($cartOwnedByB))->toBeNull();
    expect($bridge->getAppliedVouchers($cartOwnedByB))->toBeEmpty();
    expect($bridge->hasVoucher($cartOwnedByB, 'ANY-CODE'))->toBeFalse();

    expect(fn () => $bridge->applyVoucher($cartOwnedByB, 'SAVE10'))
        ->toThrow(VoucherException::class, 'not authorized');

    expect(fn () => $bridge->removeVoucher($cartOwnedByB, 'SAVE10'))
        ->toThrow(VoucherException::class, 'not authorized');

});

it('blocks global and foreign cart access even when voucher ownership is disabled', function (): void {
    config()->set('cart.owner.enabled', true);
    config()->set('cart.owner.include_global', true);
    config()->set('vouchers.owner.enabled', false);
    config()->set('vouchers.owner.include_global', true);

    $owner = User::factory()->create();
    $other = User::factory()->create();
    $attributes = ['instance' => 'default', 'identifier' => 'owner-collision', 'currency' => 'USD'];
    $global = OwnerContext::withOwner(null, fn () => Cart::query()->create($attributes));
    $foreign = OwnerContext::withOwner($other, fn () => Cart::query()->create($attributes));
    $owned = OwnerContext::withOwner($owner, fn () => Cart::query()->create($attributes));

    OwnerContext::withOwner($owner, function () use ($global, $foreign, $owned): void {
        expect(CartSnapshotAccess::allows($global))->toBeFalse()
            ->and(CartSnapshotAccess::allows($foreign))->toBeFalse()
            ->and(CartSnapshotAccess::allows($owned))->toBeTrue();

        $manager = Mockery::mock(CartInstanceManager::class);
        $manager->shouldNotReceive('resolveForSnapshot');
        app()->instance(CartInstanceManager::class, $manager);

        $bridge = new FilamentCartBridge;
        expect(fn () => $bridge->applyVoucher($global, 'SAVE10'))->toThrow(VoucherException::class)
            ->and(fn () => $bridge->removeVoucher($foreign, 'SAVE10'))->toThrow(VoucherException::class);
    });
});

it('counts only actual JSONB voucher conditions within the active owner scope', function (): void {
    config()->set('cart.owner.enabled', true);
    config()->set('cart.owner.include_global', false);
    config()->set('vouchers.owner.enabled', true);
    config()->set('vouchers.owner.include_global', false);

    $owner = User::factory()->create();
    $foreign = User::factory()->create();
    $voucherCondition = ['type' => 'voucher', 'attributes' => ['voucher_code' => 'SAVE10']];
    $nonVoucherCondition = ['type' => 'discount', 'name' => 'voucher promotion'];

    OwnerContext::withOwner($owner, function () use ($voucherCondition, $nonVoucherCondition): void {
        Cart::query()->create([
            'identifier' => 'actual-voucher',
            'instance' => 'default',
            'conditions' => [$voucherCondition, $voucherCondition],
        ]);
        Cart::query()->create([
            'identifier' => 'not-a-voucher',
            'instance' => 'default',
            'conditions' => [$nonVoucherCondition],
        ]);
        Cart::query()->create([
            'identifier' => 'empty-voucher',
            'instance' => 'default',
            'conditions' => [],
        ]);
    });

    OwnerContext::withOwner($foreign, fn () => Cart::query()->create([
        'identifier' => 'foreign-voucher',
        'instance' => 'default',
        'conditions' => [$voucherCondition],
    ]));

    OwnerContext::withOwner($owner, function (): void {
        $bridge = new FilamentCartBridge;

        expect($bridge->getVoucherCartStats()['active_carts_with_vouchers'])->toBe(1)
            ->and($bridge->countCartsWithVoucher('SAVE10'))->toBe(1);
    });
});
