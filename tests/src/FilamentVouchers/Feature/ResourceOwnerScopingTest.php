<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentVouchers\Resources\VoucherResource;
use AIArmada\FilamentVouchers\Resources\VoucherUsageResource;
use AIArmada\FilamentVouchers\Resources\VoucherWalletResource;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher as FilamentVoucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Wallet\Models\VoucherWallet;

uses(FilamentTestCase::class);

it('scopes Filament Vouchers resources to the resolved owner (including global)', function (): void {
    config()->set('vouchers.owner.enabled', true);
    config()->set('vouchers.owner.include_global', true);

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

    app()->bind(OwnerResolverInterface::class, fn (): OwnerResolverInterface => new FixedOwnerResolver($ownerA));

    $globalVoucher = OwnerContext::withOwner(null, static fn (): FilamentVoucher => FilamentVoucher::query()->create([
        'code' => 'GLOBAL-1',
        'name' => 'Global Voucher',
        'type' => VoucherType::Fixed,
        'value' => 1000,
        'currency' => 'USD',
        'status' => 'active',
        'allows_manual_redemption' => true,
        'starts_at' => now()->subDay(),
    ]));

    $ownerAVoucher = FilamentVoucher::query()->create([
        'code' => 'A-1',
        'name' => 'Owner A Voucher',
        'type' => VoucherType::Fixed,
        'value' => 1000,
        'currency' => 'USD',
        'status' => 'active',
        'allows_manual_redemption' => true,
        'starts_at' => now()->subDay(),
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => (string) $ownerA->getKey(),
    ]);

    $ownerBVoucher = OwnerContext::withOwner($ownerB, static fn () => FilamentVoucher::query()->create([
        'code' => 'B-1',
        'name' => 'Owner B Voucher',
        'type' => VoucherType::Fixed,
        'value' => 1000,
        'currency' => 'USD',
        'status' => 'active',
        'allows_manual_redemption' => true,
        'starts_at' => now()->subDay(),
        'owner_type' => $ownerB->getMorphClass(),
        'owner_id' => (string) $ownerB->getKey(),
    ]));

    $globalUsage = VoucherUsage::query()->create([
        'voucher_id' => $globalVoucher->id,
        'discount_amount' => 100,
        'currency' => 'USD',
        'channel' => VoucherUsage::CHANNEL_API,
        'used_at' => now()->subMinutes(5),
    ]);

    $ownerAUsage = VoucherUsage::query()->create([
        'voucher_id' => $ownerAVoucher->id,
        'discount_amount' => 100,
        'currency' => 'USD',
        'channel' => VoucherUsage::CHANNEL_API,
        'used_at' => now()->subMinutes(5),
    ]);

    $ownerBUsage = VoucherUsage::query()->create([
        'voucher_id' => $ownerBVoucher->id,
        'discount_amount' => 100,
        'currency' => 'USD',
        'channel' => VoucherUsage::CHANNEL_API,
        'used_at' => now()->subMinutes(5),
    ]);

    $globalWallet = VoucherWallet::query()->create([
        'voucher_id' => $globalVoucher->id,
        'holder_type' => $ownerA->getMorphClass(),
        'holder_id' => $ownerA->getKey(),
        'is_claimed' => true,
        'claimed_at' => now(),
        'is_redeemed' => false,
    ]);

    $explicitGlobalWallet = OwnerContext::withOwner(null, static fn (): VoucherWallet => VoucherWallet::query()->create([
        'voucher_id' => $globalVoucher->id,
        'holder_type' => $ownerA->getMorphClass(),
        'holder_id' => $ownerA->getKey(),
        'claimed_at' => now(),
    ]));

    $otherOwnerGlobalVoucherWallet = OwnerContext::withOwner($ownerB, static fn (): VoucherWallet => VoucherWallet::query()->create([
        'voucher_id' => $globalVoucher->id,
        'holder_type' => $ownerA->getMorphClass(),
        'holder_id' => $ownerA->getKey(),
        'claimed_at' => now(),
    ]));

    $ownerBWallet = VoucherWallet::query()->create([
        'voucher_id' => $ownerBVoucher->id,
        'holder_type' => $ownerB->getMorphClass(),
        'holder_id' => $ownerB->getKey(),
        'is_claimed' => true,
        'claimed_at' => now(),
        'is_redeemed' => false,
    ]);

    $vouchers = VoucherResource::getEloquentQuery()->pluck('id')->all();
    expect($vouchers)->toContain($globalVoucher->id, $ownerAVoucher->id)
        ->not->toContain($ownerBVoucher->id);

    $usages = VoucherUsageResource::getEloquentQuery()->pluck('id')->all();
    expect($usages)->toContain($globalUsage->id, $ownerAUsage->id)
        ->not->toContain($ownerBUsage->id);

    $wallets = VoucherWalletResource::getEloquentQuery()->pluck('id')->all();
    expect($wallets)->toContain($globalWallet->id)
        ->not->toContain($ownerBWallet->id, $explicitGlobalWallet->id, $otherOwnerGlobalVoucherWallet->id);
});

it('can exclude global records from Filament Vouchers resources', function (): void {
    config()->set('vouchers.owner.enabled', true);
    config()->set('vouchers.owner.include_global', false);

    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a-2@example.com',
        'password' => 'secret',
    ]);

    app()->bind(OwnerResolverInterface::class, fn (): OwnerResolverInterface => new FixedOwnerResolver($ownerA));

    $globalVoucher = OwnerContext::withOwner(null, static fn (): FilamentVoucher => FilamentVoucher::query()->create([
        'code' => 'GLOBAL-2',
        'name' => 'Global Voucher',
        'type' => VoucherType::Fixed,
        'value' => 1000,
        'currency' => 'USD',
        'status' => 'active',
        'allows_manual_redemption' => true,
        'starts_at' => now()->subDay(),
    ]));

    $ownerAVoucher = FilamentVoucher::query()->create([
        'code' => 'A-2',
        'name' => 'Owner A Voucher',
        'type' => VoucherType::Fixed,
        'value' => 1000,
        'currency' => 'USD',
        'status' => 'active',
        'allows_manual_redemption' => true,
        'starts_at' => now()->subDay(),
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => (string) $ownerA->getKey(),
    ]);

    $globalUsage = VoucherUsage::query()->create([
        'voucher_id' => $globalVoucher->id,
        'discount_amount' => 100,
        'currency' => 'USD',
        'channel' => VoucherUsage::CHANNEL_API,
        'used_at' => now()->subMinutes(5),
    ]);

    $ownerAUsage = VoucherUsage::query()->create([
        'voucher_id' => $ownerAVoucher->id,
        'discount_amount' => 100,
        'currency' => 'USD',
        'channel' => VoucherUsage::CHANNEL_API,
        'used_at' => now()->subMinutes(5),
    ]);

    $vouchers = VoucherResource::getEloquentQuery()->pluck('id')->all();
    expect($vouchers)->toContain($ownerAVoucher->id)
        ->not->toContain($globalVoucher->id);

    $usages = VoucherUsageResource::getEloquentQuery()->pluck('id')->all();
    expect($usages)->toContain($ownerAUsage->id)
        ->not->toContain($globalUsage->id);
});
