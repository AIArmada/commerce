<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Wallet\Api\DeletedVoucherWalletCleanup;
use AIArmada\Vouchers\Features\Wallet\Models\VoucherWallet;
use AIArmada\Vouchers\Services\VoucherService;
use Akaunting\Money\Money;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('cleans voucher usage and wallet rows through the application lifecycle without foreign keys', function (string $mode): void {
    $customer = User::factory()->create();
    $originalConnection = DB::getDefaultConnection();
    $connection = 'voucher-cascade';

    config([
        'database.connections.' . $connection => PostgresTestDatabase::isolatedConfiguration(),
        'vouchers.owner.enabled' => false,
        'vouchers.wallet.enabled' => true,
    ]);

    DB::setDefaultConnection($connection);
    Schema::clearResolvedInstance('db.schema');

    try {
        $migrationDirectory = dirname(__DIR__, 4) . '/packages/vouchers/database/migrations';

        foreach (glob($migrationDirectory . '/*.php') as $file) {
            (require $file)->up();
        }

        Schema::table((new VoucherUsage)->getTable(), function (Blueprint $table): void {
            $table->dropForeign(['voucher_id']);
        });
        Schema::table((new VoucherWallet)->getTable(), function (Blueprint $table): void {
            $table->dropForeign(['voucher_id']);
        });

        $voucher = Voucher::create([
            'code' => 'CASCADEDELETE',
            'name' => 'Cascade deletion',
            'type' => 'fixed',
            'value' => 100,
            'currency' => 'MYR',
            'status' => 'active',
        ]);

        $service = app(VoucherService::class);
        $service->recordUsage($voucher->code, Money::MYR(100), redeemedBy: $customer);
        $wallet = $service->addToWallet($voucher->code, $customer);
        $usage = $voucher->usages()->sole();

        expect(fn () => DB::transaction(fn () => app(DeletedVoucherWalletCleanup::class)->purgeDeletedVoucher($voucher->id, $connection)))
            ->toThrow(LogicException::class)
            ->and(VoucherWallet::query()->whereKey($wallet->id)->exists())->toBeTrue();

        $deleted = match ($mode) {
            'service' => $service->delete($voucher->code),
            'quiet' => $voucher->deleteQuietly(),
            default => $voucher->delete(),
        };

        expect($deleted)->toBeTrue()
            ->and(VoucherUsage::query()->whereKey($usage->getKey())->exists())->toBeFalse()
            ->and(VoucherWallet::query()->whereKey($wallet->id)->exists())->toBeFalse();

        $stale = new VoucherWallet([
            'voucher_id' => $voucher->id,
            'holder_id' => $customer->id,
            'holder_type' => $customer->getMorphClass(),
        ]);

        expect(fn () => $stale->saveQuietly())->toThrow(ModelNotFoundException::class)
            ->and(VoucherWallet::query()->where('voucher_id', $voucher->id)->exists())->toBeFalse();
    } finally {
        DB::setDefaultConnection($originalConnection);
        Schema::clearResolvedInstance('db.schema');
        DB::purge($connection);
    }
})->with([
    'model deletion' => 'model',
    'quiet model deletion' => 'quiet',
    'service deletion' => 'service',
]);
