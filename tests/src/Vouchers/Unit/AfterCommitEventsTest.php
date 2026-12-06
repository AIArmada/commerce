<?php

declare(strict_types=1);

use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Events\VoucherCreated;
use AIArmada\Vouchers\Events\VoucherExpired;
use AIArmada\Vouchers\Events\VoucherUsageRecorded;
use AIArmada\Vouchers\Features\Lifecycle\Actions\CreateVoucher;
use AIArmada\Vouchers\Features\Lifecycle\Actions\ExpireVoucher;
use AIArmada\Vouchers\Features\Lifecycle\Actions\RecordVoucherUsage;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Lifecycle\States\Active;
use Akaunting\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

it('dispatches creation events only after the outermost transaction commits', function (): void {
    Event::fake([VoucherCreated::class]);

    $voucher = DB::transaction(function (): VoucherData {
        $voucher = CreateVoucher::run([
            'code' => 'AFTER-COMMIT',
            'type' => VoucherType::Fixed,
            'value' => 100,
            'currency' => 'USD',
        ]);

        Event::assertNotDispatched(VoucherCreated::class);

        return $voucher;
    });

    expect($voucher->code)->toBe('AFTER-COMMIT');

    Event::assertDispatched(VoucherCreated::class);
});

it('discards creation events when the outermost transaction rolls back', function (): void {
    Event::fake([VoucherCreated::class]);

    expect(fn () => DB::transaction(function (): void {
        CreateVoucher::run([
            'code' => 'ROLLED-BACK',
            'type' => VoucherType::Fixed,
            'value' => 100,
            'currency' => 'USD',
        ]);

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class);

    expect(Voucher::query()->where('code', 'ROLLED-BACK')->exists())->toBeFalse();

    Event::assertNotDispatched(VoucherCreated::class);
});

it('discards expiration events when the outer transaction rolls back', function (): void {
    $voucher = Voucher::query()->create([
        'code' => 'EXPIRE-ROLLBACK',
        'name' => 'Expire rollback',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    Event::fake([VoucherExpired::class]);

    expect(fn () => DB::transaction(function () use ($voucher): void {
        ExpireVoucher::run($voucher->code);

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class);

    expect($voucher->fresh()->status)->toBeInstanceOf(Active::class);

    Event::assertNotDispatched(VoucherExpired::class);
});

it('discards usage events when the outer transaction rolls back', function (): void {
    $voucher = Voucher::query()->create([
        'code' => 'USAGE-ROLLBACK',
        'name' => 'Usage rollback',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    Event::fake([VoucherUsageRecorded::class]);

    expect(fn () => DB::transaction(function () use ($voucher): void {
        RecordVoucherUsage::run($voucher->code, Money::USD(100), metadata: ['idempotency_key' => 'rollback']);

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class);

    expect(VoucherUsage::query()->where('voucher_id', $voucher->id)->count())->toBe(0);

    Event::assertNotDispatched(VoucherUsageRecorded::class);
});
