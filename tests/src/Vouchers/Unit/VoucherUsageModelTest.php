<?php

declare(strict_types=1);

use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherDeletion;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function createVoucherForUsageTest(string $code = 'USAGE-TEST'): Voucher
{
    return Voucher::create([
        'code' => $code,
        'name' => 'Test Voucher for Usage',
        'type' => VoucherType::Percentage,
        'value' => 1000,
    ]);
}

describe('VoucherUsage Model', function (): void {
    it('creates usage record with correct attributes', function (): void {
        $voucher = createVoucherForUsageTest();
        $usedAt = Carbon::now();

        $usage = VoucherUsage::create([
            'voucher_id' => $voucher->id,
            'discount_amount' => 1500,
            'currency' => 'MYR',
            'channel' => VoucherUsage::CHANNEL_AUTOMATIC,
            'used_at' => $usedAt,
            'metadata' => ['order_id' => 'order-456'],
            'target_definition' => ['products' => ['sku-1', 'sku-2']],
        ]);

        $usage->refresh();

        expect($usage->id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/')
            ->and($usage)->toBeInstanceOf(VoucherUsage::class)
            ->and($usage->voucher_id)->toBe($voucher->id)
            ->and($usage->discount_amount)->toBe(1500)
            ->and($usage->currency)->toBe('MYR')
            ->and($usage->channel)->toBe('automatic')
            ->and($usage->used_at->toDateTimeString())->toBe($usedAt->toDateTimeString())
            ->and($usage->metadata)->toBe(['order_id' => 'order-456'])
            ->and($usage->target_definition)->toBe(['products' => ['sku-1', 'sku-2']])
            ->and($usage->voucher)->toBeInstanceOf(Voucher::class)
            ->and($usage->voucher->id)->toBe($voucher->id)
            ->and($usage->voucher->code)->toBe('USAGE-TEST');
    });

    it('stores notes correctly', function (): void {
        $voucher = createVoucherForUsageTest('NOTES-TEST');
        $usage = VoucherUsage::create([
            'voucher_id' => $voucher->id,
            'discount_amount' => 750,
            'currency' => 'MYR',
            'channel' => VoucherUsage::CHANNEL_MANUAL,
            'notes' => 'Customer service approved this discount',
            'used_at' => now(),
        ]);

        expect($usage->refresh()->notes)->toBe('Customer service approved this discount');
    });

    it('allows polymorphic redeemedBy relationship', function (): void {
        $voucher = createVoucherForUsageTest('MORPH-TEST');
        $usage = VoucherUsage::create([
            'voucher_id' => $voucher->id,
            'discount_amount' => 500,
            'currency' => 'MYR',
            'channel' => VoucherUsage::CHANNEL_API,
            'redeemed_by_type' => 'user',
            'redeemed_by_id' => '018f0000-0000-7000-8000-000000000625',
            'used_at' => now(),
        ]);

        expect($usage->refresh()->redeemed_by_type)->toBe('user')
            ->and($usage->redeemed_by_id)->toBe('018f0000-0000-7000-8000-000000000625');
    });
});

describe('VoucherUsage with Voucher Relationship', function (): void {

    it('correctly tracks multiple usages', function (): void {
        $voucher = createVoucherForUsageTest('MULTI-USAGE');

        for ($i = 0; $i < 5; $i++) {
            VoucherUsage::create([
                'voucher_id' => $voucher->id,
                'discount_amount' => 100 * ($i + 1),
                'currency' => 'MYR',
                'channel' => $i % 2 === 0 ? VoucherUsage::CHANNEL_AUTOMATIC : VoucherUsage::CHANNEL_API,
                'used_at' => now()->addMinutes($i),
            ]);
        }

        $voucher->refresh();

        expect($voucher->usages)->toHaveCount(5)
            ->and($voucher->usages->sum('discount_amount'))->toBe(1500);
    });
});

describe('Voucher deletion usage lifecycle', function (): void {
    beforeEach(function (): void {
        config()->set('vouchers.owner.enabled', false);

        Schema::table((new VoucherUsage)->getTable(), function (Blueprint $table): void {
            $table->dropForeign(['voucher_id']);
        });
    });

    it('cleans only the deleted voucher usage without a database cascade', function (): void {
        $deleted = createVoucherForUsageTest('DELETE-USAGE');
        $retained = createVoucherForUsageTest('RETAIN-USAGE');

        foreach ([$deleted, $deleted, $retained] as $voucher) {
            VoucherUsage::create([
                'voucher_id' => $voucher->id,
                'discount_amount' => 100,
                'currency' => 'MYR',
                'used_at' => now(),
            ]);
        }

        expect(app(VoucherDeletion::class)->handle($deleted->id))->toBeTrue()
            ->and(Voucher::query()->whereKey($deleted->id)->exists())->toBeFalse()
            ->and(VoucherUsage::query()->where('voucher_id', $deleted->id)->exists())->toBeFalse()
            ->and(VoucherUsage::query()->where('voucher_id', $retained->id)->count())->toBe(1)
            ->and(app(VoucherDeletion::class)->handle($deleted->id))->toBeFalse();
    });

    it('preserves usage when voucher deletion is cancelled', function (): void {
        $voucher = createVoucherForUsageTest('CANCEL-USAGE');
        $usage = VoucherUsage::create([
            'voucher_id' => $voucher->id,
            'discount_amount' => 100,
            'currency' => 'MYR',
            'used_at' => now(),
        ]);

        Voucher::deleting(static fn (Voucher $record): bool => $record->id !== $voucher->id);

        expect(app(VoucherDeletion::class)->handle($voucher->id))->toBeFalse()
            ->and(Voucher::query()->whereKey($voucher->id)->exists())->toBeTrue()
            ->and(VoucherUsage::query()->whereKey($usage->id)->exists())->toBeTrue();
    });

    it('rolls back voucher deletion if usage cleanup fails', function (): void {
        $voucher = createVoucherForUsageTest('ROLLBACK-USAGE');
        $usage = VoucherUsage::create([
            'voucher_id' => $voucher->id,
            'discount_amount' => 100,
            'currency' => 'MYR',
            'used_at' => now(),
        ]);
        $original = config('vouchers.database.tables.voucher_usage');
        config()->set('vouchers.database.tables.voucher_usage', 'missing_voucher_usage_cleanup');

        try {
            expect(fn () => app(VoucherDeletion::class)->handle($voucher->id))->toThrow(QueryException::class);
        } finally {
            config()->set('vouchers.database.tables.voucher_usage', $original);
        }

        expect(Voucher::query()->whereKey($voucher->id)->exists())->toBeTrue()
            ->and(VoucherUsage::query()->whereKey($usage->id)->exists())->toBeTrue();
    });

    it('rolls back deleted vouchers and usage when a later batch member fails', function (): void {
        $voucher = createVoucherForUsageTest('BATCH-USAGE');
        $usage = VoucherUsage::create([
            'voucher_id' => $voucher->id,
            'discount_amount' => 100,
            'currency' => 'MYR',
            'used_at' => now(),
        ]);

        expect(fn () => app(VoucherDeletion::class)->handleMany([$voucher->id, 'ffffffff-ffff-ffff-ffff-ffffffffffff']))
            ->toThrow(RuntimeException::class)
            ->and(Voucher::query()->whereKey($voucher->id)->exists())->toBeTrue()
            ->and(VoucherUsage::query()->whereKey($usage->id)->exists())->toBeTrue();
    });

    it('rejects direct and quiet usage creation after the voucher is deleted without a foreign key', function (bool $quiet): void {
        $voucher = createVoucherForUsageTest('STALE-USAGE');

        expect(app(VoucherDeletion::class)->handle($voucher->id))->toBeTrue();

        $usage = new VoucherUsage([
            'voucher_id' => $voucher->id,
            'discount_amount' => 100,
            'currency' => 'MYR',
            'used_at' => now(),
        ]);

        expect(fn () => $quiet ? $usage->saveQuietly() : $usage->save())->toThrow(ModelNotFoundException::class)
            ->and(VoucherUsage::query()->where('voucher_id', $voucher->id)->exists())->toBeFalse();
    })->with([false, true]);

    it('prevents reassigning an existing usage to another voucher', function (): void {
        $voucher = createVoucherForUsageTest('ORIGINAL-USAGE');
        $other = createVoucherForUsageTest('OTHER-USAGE');

        $usage = VoucherUsage::create([
            'voucher_id' => $voucher->id,
            'discount_amount' => 100,
            'currency' => 'MYR',
            'used_at' => now(),
        ]);

        $usage->voucher_id = $other->id;

        expect(fn () => $usage->save())->toThrow(InvalidArgumentException::class)
            ->and($usage->fresh()->voucher_id)->toBe($voucher->id);
    });

    it('cleans usage on direct and quiet voucher model deletion', function (bool $quiet): void {
        $voucher = createVoucherForUsageTest('DIRECT-DELETE-USAGE');

        $usage = VoucherUsage::create([
            'voucher_id' => $voucher->id,
            'discount_amount' => 100,
            'currency' => 'MYR',
            'used_at' => now(),
        ]);

        expect($quiet ? $voucher->deleteQuietly() : $voucher->delete())->toBeTrue()
            ->and(VoucherUsage::query()->whereKey($usage->id)->exists())->toBeFalse();
    })->with([false, true]);

    it('rejects bulk deletion bypasses and preserves the voucher usage', function (): void {
        $voucher = createVoucherForUsageTest('BULK-DELETE-USAGE');

        $usage = VoucherUsage::create([
            'voucher_id' => $voucher->id,
            'discount_amount' => 100,
            'currency' => 'MYR',
            'used_at' => now(),
        ]);

        expect(fn () => Voucher::query()->whereKey($voucher->id)->delete())->toThrow(LogicException::class)
            ->and(fn () => Voucher::query()->whereKey($voucher->id)->forceDelete())->toThrow(LogicException::class)
            ->and(fn () => Voucher::query()->truncate())->toThrow(LogicException::class)
            ->and(VoucherUsage::query()->whereKey($usage->id)->exists())->toBeTrue()
            ->and(Voucher::destroy($voucher->id))->toBe(1)
            ->and(VoucherUsage::query()->whereKey($usage->id)->exists())->toBeFalse();
    });
});
