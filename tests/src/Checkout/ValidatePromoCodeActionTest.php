<?php

declare(strict_types=1);

use AIArmada\Checkout\Actions\ValidatePromoCodeAction;
use AIArmada\Promotions\Enums\PromotionType;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Promotions\Runtime\PromotionServiceInterface;
use AIArmada\Promotions\Services\PromotionService;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;

beforeEach(function (): void {
    app()->bind(PromotionServiceInterface::class, PromotionService::class);
});

it('accepts a free shipping voucher with a zero monetary discount', function (): void {
    Voucher::query()->create([
        'code' => 'FREESHIP',
        'name' => 'Free Shipping',
        'type' => VoucherType::FreeShipping,
        'value' => 0,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    $result = app(ValidatePromoCodeAction::class)->handle('FREESHIP', ['subtotal' => 10000], 'USD');

    expect($result->valid)->toBeTrue()
        ->and($result->type)->toBe('voucher')
        ->and($result->label)->toBe('Free Shipping')
        ->and($result->discount)->toBe(0);
});

it('evaluates promotion minimum purchase rules against array contexts', function (): void {
    Promotion::query()->create([
        'name' => 'Minimum spend',
        'code' => 'MIN50',
        'type' => PromotionType::Fixed,
        'discount_value' => 500,
        'is_active' => true,
        'min_purchase_amount' => 5000,
    ]);

    $result = app(ValidatePromoCodeAction::class)->handle('MIN50', ['subtotal' => 6000], 'USD');

    expect($result->valid)->toBeTrue()
        ->and($result->type)->toBe('promotion')
        ->and($result->discount)->toBe(500);
});

it('surfaces the voucher eligibility reason when no promotion matches', function (): void {
    Voucher::query()->create([
        'code' => 'EXPIRED',
        'name' => 'Expired Voucher',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
        'expires_at' => now()->subDay(),
    ]);

    $result = app(ValidatePromoCodeAction::class)->handle('EXPIRED', ['subtotal' => 6000], 'USD');

    expect($result->valid)->toBeFalse()
        ->and($result->error)->toContain('expired');
});
