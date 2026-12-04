<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\VouchersEngine\VoucherSchemaEngineTestCase;
use AIArmada\FilamentVouchers\Support\VoucherCartConditionQuery;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(VoucherSchemaEngineTestCase::class);

it('enforces portable global and active wallet uniqueness on the configured engine', function (): void {
    expect(Schema::hasTable('vouchers'))->toBeTrue()
        ->and(Schema::hasTable('promotions'))->toBeTrue()
        ->and(Schema::hasTable('voucher_wallets'))->toBeTrue();

    $voucher = [
        'id' => Str::uuid()->toString(),
        'code' => 'ENGINE-GLOBAL',
        'name' => 'Engine Global',
        'type' => 'fixed',
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
    ];

    DB::table('vouchers')->insert($voucher);

    expect(fn () => DB::transaction(fn () => DB::table('vouchers')->insert([
        ...$voucher,
        'id' => Str::uuid()->toString(),
        'name' => 'Engine Global Duplicate',
    ])))->toThrow(QueryException::class);

    DB::table('vouchers')->insert([
        ...$voucher,
        'id' => Str::uuid()->toString(),
        'owner_type' => 'store',
        'owner_id' => Str::uuid()->toString(),
        'name' => 'Engine Owned',
    ]);

    $promotion = [
        'id' => Str::uuid()->toString(),
        'name' => 'Engine Promotion',
        'code' => 'ENGINE-PROMO',
        'type' => 'percentage',
        'discount_value' => 10,
    ];

    DB::table('promotions')->insert($promotion);

    expect(fn () => DB::transaction(fn () => DB::table('promotions')->insert([
        ...$promotion,
        'id' => Str::uuid()->toString(),
        'name' => 'Engine Promotion Duplicate',
    ])))->toThrow(QueryException::class);

    $wallet = [
        'id' => Str::uuid()->toString(),
        'voucher_id' => $voucher['id'],
        'holder_type' => 'user',
        'holder_id' => Str::uuid()->toString(),
        'claimed_at' => now(),
    ];

    DB::table('voucher_wallets')->insert($wallet);

    expect(fn () => DB::transaction(fn () => DB::table('voucher_wallets')->insert([
        ...$wallet,
        'id' => Str::uuid()->toString(),
    ])))->toThrow(QueryException::class);

    DB::table('voucher_wallets')->insert([
        ...$wallet,
        'id' => Str::uuid()->toString(),
        'redeemed_at' => now(),
    ]);

    $ownerType = 'store';
    $ownerId = Str::uuid()->toString();

    $ownedWallet = [
        ...$wallet,
        'id' => Str::uuid()->toString(),
        'owner_type' => $ownerType,
        'owner_id' => $ownerId,
    ];

    DB::table('voucher_wallets')->insert($ownedWallet);

    expect(fn () => DB::transaction(fn () => DB::table('voucher_wallets')->insert([
        ...$ownedWallet,
        'id' => Str::uuid()->toString(),
    ])))->toThrow(QueryException::class);
});

it('matches structured voucher cart conditions on the configured engine', function (): void {
    Schema::create('engine_conditions', function (Blueprint $table): void {
        $table->jsonb('conditions')->nullable();
    });

    $model = new class extends Model
    {
        protected $table = 'engine_conditions';

        public $timestamps = false;
    };

    DB::table('engine_conditions')->insert([
        'conditions' => json_encode([
            'padding',
            ['type' => 'discount', 'attributes' => ['voucher_code' => 'ENGINE10']],
            ['type' => 'voucher', 'attributes' => ['voucher_code' => 'ENGINE10']],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
    ]);

    DB::table('engine_conditions')->insert([
        'conditions' => json_encode([
            ['type' => 'voucher', 'attributes' => []],
            ['type' => 'discount', 'attributes' => ['voucher_code' => 'SPLIT10']],
        ], JSON_THROW_ON_ERROR),
    ]);

    expect(VoucherCartConditionQuery::apply($model->newQuery(), 'ENGINE10')->count())->toBe(1)
        ->and(VoucherCartConditionQuery::apply($model->newQuery(), 'SPLIT10')->count())->toBe(0);
});
