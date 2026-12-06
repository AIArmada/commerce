<?php

declare(strict_types=1);

use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot as Cart;
use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentVouchers\Support\CartSnapshotAccess;
use AIArmada\FilamentVouchers\Support\VoucherCartConditionQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(FilamentTestCase::class);

function cartWithVoucherCondition(string $identifier, string $code): Cart
{
    return Cart::query()->create([
        'instance' => 'default',
        'identifier' => $identifier,
        'currency' => 'USD',
        'subtotal' => 10000,
        'total' => 10000,
        'conditions' => [[
            'name' => 'voucher_' . $code,
            'type' => 'voucher',
            'value' => '-10%',
            'attributes' => [
                'voucher_code' => $code,
                'voucher_type' => 'percentage',
            ],
        ]],
    ]);
}

it('matches the voucher_code JSON key literally', function (): void {
    cartWithVoucherCondition('voucher-query-match', 'SAVE10');
    Cart::query()->create([
        'instance' => 'default',
        'identifier' => 'voucher-query-unrelated',
        'currency' => 'USD',
        'subtotal' => 10000,
        'total' => 10000,
        'conditions' => [[
            'name' => 'other',
            'type' => 'discount',
            'attributes' => ['code' => 'SAVE10'],
        ]],
    ]);

    expect(VoucherCartConditionQuery::apply(Cart::query(), 'save10')->count())->toBe(0)
        ->and(VoucherCartConditionQuery::apply(Cart::query(), 'SAVE%')->count())->toBe(0)
        ->and(VoucherCartConditionQuery::apply(Cart::query(), 'SAVE10')->count())->toBe(1);
});

it('matches type and voucher code in the same condition across multiple entries', function (): void {
    $cart = cartWithVoucherCondition('voucher-query-multiple', 'SAVE20');
    $cart->forceFill([
        'conditions' => [
            ['name' => 'other', 'type' => 'discount', 'attributes' => ['voucher_code' => 'SAVE20']],
            ['name' => 'voucher_SAVE10', 'type' => 'voucher', 'attributes' => ['voucher_code' => 'SAVE10']],
            ['name' => 'unrelated', 'type' => 'voucher', 'attributes' => ['code' => 'SAVE20']],
            ['name' => 'voucher_SAVE20', 'type' => 'voucher', 'attributes' => ['voucher_code' => 'SAVE20']],
        ],
    ])->save();

    expect(VoucherCartConditionQuery::apply(Cart::query(), 'SAVE20')->count())->toBe(1)
        ->and(VoucherCartConditionQuery::apply(Cart::query(), 'SAVE10')->count())->toBe(1)
        ->and(VoucherCartConditionQuery::apply(Cart::query(), 'save20')->count())->toBe(0);
});

it('does not match split condition shape where type and voucher code live in different entries', function (): void {
    Cart::query()->create([
        'instance' => 'default',
        'identifier' => 'voucher-query-split',
        'currency' => 'USD',
        'subtotal' => 10000,
        'total' => 10000,
        'conditions' => [
            ['name' => 'voucher_type_only', 'type' => 'voucher', 'attributes' => []],
            ['name' => 'code_only', 'type' => 'discount', 'attributes' => ['voucher_code' => 'SPLIT10']],
        ],
    ]);

    expect(VoucherCartConditionQuery::apply(Cart::query(), 'SPLIT10')->count())->toBe(0);
});

it('matches pretty printed JSON and ignores non-object entries', function (): void {
    $table = (new Cart)->getTable();
    $encoded = json_encode([
        'padding',
        ['name' => 'nested', 'type' => 'voucher', 'attributes' => ['voucher_code' => 'WHITESPACE10']],
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    DB::table($table)->insert([
        'id' => (string) Str::uuid(),
        'instance' => 'default',
        'identifier' => 'voucher-query-whitespace',
        'currency' => 'USD',
        'subtotal' => 10000,
        'total' => 10000,
        'conditions' => $encoded,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(VoucherCartConditionQuery::apply(Cart::query(), 'WHITESPACE10')->count())->toBe(1);
});

it('scopes voucher cart counts to the effective owner', function (): void {
    config()->set('cart.owner.enabled', true);
    config()->set('cart.owner.include_global', false);

    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    OwnerContext::withOwner($ownerA, fn () => cartWithVoucherCondition('voucher-query-owner-a', 'OWNER10'));
    OwnerContext::withOwner($ownerB, fn () => cartWithVoucherCondition('voucher-query-owner-b', 'OWNER10'));

    $countForA = OwnerContext::withOwner($ownerA, fn (): int => VoucherCartConditionQuery::apply(
        CartSnapshotAccess::scope(Cart::query()),
        'OWNER10',
    )->count());

    $countForB = OwnerContext::withOwner($ownerB, fn (): int => VoucherCartConditionQuery::apply(
        CartSnapshotAccess::scope(Cart::query()),
        'OWNER10',
    )->count());

    expect($countForA)->toBe(1)
        ->and($countForB)->toBe(1);
});
