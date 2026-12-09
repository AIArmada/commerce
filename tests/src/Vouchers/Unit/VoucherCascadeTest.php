<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\Vouchers\Features\Lifecycle\Actions\DeleteVoucher;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherCatalog;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherLookupInvalidation;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Wallet\Api\DeletedVoucherWalletCleanup;
use AIArmada\Vouchers\Features\Wallet\Models\VoucherWallet;
use AIArmada\Vouchers\Services\VoucherService;
use Akaunting\Money\Money;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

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

        expect(Schema::getForeignKeys((new VoucherUsage)->getTable()))->toBe([])
            ->and(Schema::getForeignKeys((new VoucherWallet)->getTable()))->toBe([]);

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

        expect(fn () => DB::transaction(fn () => app(DeleteVoucher::class)->purgeDeletedReferences($voucher->id, DB::connection($connection))))
            ->toThrow(LogicException::class)
            ->and(VoucherUsage::query()->whereKey($usage->getKey())->exists())->toBeTrue();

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

/** @param Closure(Connection, Connection): void $test */
function withVoucherDeletionConnections(Closure $test): void
{
    $original = DB::getDefaultConnection();
    $configuration = PostgresTestDatabase::isolatedConfiguration();

    config([
        'database.connections.voucher_first' => $configuration,
        'database.connections.voucher_second' => $configuration,
        'vouchers.owner.enabled' => false,
        'activitylog.enabled' => false,
        'audit.enabled' => false,
    ]);

    $first = DB::connection('voucher_first');
    $second = DB::connection('voucher_second');

    try {
        DB::setDefaultConnection('voucher_first');
        Schema::clearResolvedInstance('db.schema');

        foreach (glob(dirname(__DIR__, 4) . '/packages/vouchers/database/migrations/*.php') as $file) {
            (require $file)->up();
        }

        $second->statement("SET lock_timeout = '500ms'");

        $test($first, $second);
    } finally {
        foreach ([$first, $second] as $connection) {
            while ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        }

        DB::setDefaultConnection($original);
        Schema::clearResolvedInstance('db.schema');
        DB::purge('voucher_second');
        DB::purge('voucher_first');
    }
}

function createVoucherDeletionReference(string $connection, string $voucherId, string $kind): VoucherUsage | VoucherWallet
{
    if ($kind === 'usage') {
        return VoucherUsage::on($connection)->create([
            'voucher_id' => $voucherId,
            'discount_amount' => 100,
            'currency' => 'MYR',
            'used_at' => now(),
        ]);
    }

    return VoucherWallet::on($connection)->create([
        'voucher_id' => $voucherId,
        'holder_type' => 'user',
        'holder_id' => (string) Str::uuid(),
        'claimed_at' => now(),
    ]);
}

function createVoucherForDeletionConcurrency(): Voucher
{
    return Voucher::create([
        'code' => 'CONCURRENT-DELETE',
        'name' => 'Concurrent deletion',
        'type' => 'fixed',
        'value' => 100,
        'currency' => 'MYR',
        'status' => 'active',
    ]);
}

it('serializes voucher deletion behind an in-flight dependent insertion', function (string $kind): void {
    withVoucherDeletionConnections(function (Connection $first, Connection $second) use ($kind): void {
        $voucher = createVoucherForDeletionConcurrency();

        $first->beginTransaction();
        $reference = createVoucherDeletionReference('voucher_first', $voucher->id, $kind);
        $competing = Voucher::on('voucher_second')->findOrFail($voucher->id);

        expect(fn () => $competing->delete())->toThrow(QueryException::class, '55P03')
            ->and($second->table($reference->getTable())->where('voucher_id', $voucher->id)->exists())->toBeFalse();

        $first->commit();

        expect($second->table($reference->getTable())->where('voucher_id', $voucher->id)->count())->toBe(1)
            ->and($competing->delete())->toBeTrue()
            ->and($second->table($reference->getTable())->where('voucher_id', $voucher->id)->exists())->toBeFalse()
            ->and(Voucher::on('voucher_second')->whereKey($voucher->id)->exists())->toBeFalse();
    });
})->with(['usage', 'wallet']);

it('serializes dependent insertion behind voucher deletion and respects its outcome', function (string $kind, bool $commit): void {
    withVoucherDeletionConnections(function (Connection $first, Connection $second) use ($kind, $commit): void {
        $voucher = createVoucherForDeletionConcurrency();

        $first->beginTransaction();
        expect($voucher->deleteQuietly())->toBeTrue();

        expect(fn () => createVoucherDeletionReference('voucher_second', $voucher->id, $kind))
            ->toThrow(QueryException::class, '55P03');

        $table = $kind === 'usage' ? (new VoucherUsage)->getTable() : (new VoucherWallet)->getTable();

        if ($commit) {
            $first->commit();

            expect(fn () => createVoucherDeletionReference('voucher_second', $voucher->id, $kind))
                ->toThrow(ModelNotFoundException::class)
                ->and($second->table($table)->where('voucher_id', $voucher->id)->exists())->toBeFalse();

            return;
        }

        $first->rollBack();

        expect(createVoucherDeletionReference('voucher_second', $voucher->id, $kind)->exists)->toBeTrue()
            ->and($second->table($table)->where('voucher_id', $voucher->id)->count())->toBe(1);
    });
})->with([
    'usage commit' => ['usage', true],
    'usage rollback' => ['usage', false],
    'wallet commit' => ['wallet', true],
    'wallet rollback' => ['wallet', false],
]);

it('allows independent voucher references and wallet claim lookups to share the parent lock', function (string $kind): void {
    withVoucherDeletionConnections(function (Connection $first, Connection $second) use ($kind): void {
        $voucher = createVoucherForDeletionConcurrency();

        $first->beginTransaction();
        $reference = createVoucherDeletionReference('voucher_first', $voucher->id, $kind);

        $second->beginTransaction();
        DB::setDefaultConnection('voucher_second');

        try {
            expect(app(VoucherCatalog::class)->lockForWalletClaim($voucher->code, $voucher->id, 'user', (string) Str::uuid()))->toBe($voucher->id);
            expect(createVoucherDeletionReference('voucher_second', $voucher->id, $kind)->exists)->toBeTrue();
            $second->commit();
        } finally {
            DB::setDefaultConnection('voucher_first');
        }

        $first->commit();

        expect($second->table($reference->getTable())->where('voucher_id', $voucher->id)->count())->toBe(2);
    });
})->with(['usage', 'wallet']);

it('rejects malformed voucher reference identities before querying PostgreSQL', function (string $kind): void {
    withVoucherDeletionConnections(function (Connection $first, Connection $second) use ($kind): void {
        expect(fn () => createVoucherDeletionReference('voucher_first', 'not-a-uuid', $kind))->toThrow(ModelNotFoundException::class);
    });
})->with(['usage', 'wallet']);

it('invalidates deleted voucher identity only after the outer transaction commits', function (bool $commit): void {
    withVoucherDeletionConnections(function (Connection $first, Connection $second) use ($commit): void {
        $first->setTransactionManager(new DatabaseTransactionsManager);
        $voucher = createVoucherForDeletionConcurrency();
        $invalidations = 0;
        $cache = Mockery::mock(VoucherLookupInvalidation::class);
        $cache->shouldReceive('forgetIdentity')->with($voucher->code, null, null, 'voucher_first')
            ->times($commit ? 1 : 0)
            ->andReturnUsing(function () use (&$invalidations): void {
                $invalidations++;
            });
        app()->instance(VoucherLookupInvalidation::class, $cache);

        $first->beginTransaction();
        expect($voucher->deleteQuietly())->toBeTrue()
            ->and($invalidations)->toBe(0);

        if ($commit) {
            $first->commit();
        } else {
            $first->rollBack();
        }

        expect($invalidations)->toBe($commit ? 1 : 0)
            ->and(Voucher::on('voucher_second')->whereKey($voucher->id)->exists())->toBe(! $commit);
    });
})->with([true, false]);

it('protects quiet dependent saves with the same reference lock and connection as ordinary saves', function (string $kind): void {
    withVoucherDeletionConnections(function (Connection $first, Connection $second) use ($kind): void {
        $voucher = createVoucherForDeletionConcurrency();
        $reference = $kind === 'usage'
            ? new VoucherUsage([
                'voucher_id' => $voucher->id,
                'discount_amount' => 100,
                'currency' => 'MYR',
                'used_at' => now(),
            ])
            : new VoucherWallet([
                'voucher_id' => $voucher->id,
                'holder_type' => 'user',
                'holder_id' => (string) Str::uuid(),
                'claimed_at' => now(),
            ]);
        $reference->setConnection('voucher_second');

        $first->beginTransaction();
        expect($voucher->deleteQuietly())->toBeTrue();

        expect(fn () => $reference->saveQuietly())->toThrow(QueryException::class, '55P03')
            ->and($second->transactionLevel())->toBe(0)
            ->and($reference->exists)->toBeFalse();

        $first->rollBack();

        expect($reference->saveQuietly())->toBeTrue()
            ->and($second->table($reference->getTable())->where('voucher_id', $voucher->id)->count())->toBe(1);

        $reference->metadata = ['save_mode' => 'ordinary'];
        expect($reference->save())->toBeTrue()
            ->and($reference->fresh()?->metadata)->toBe(['save_mode' => 'ordinary']);

        $reference->metadata = ['save_mode' => 'quiet'];
        expect($reference->saveQuietly())->toBeTrue()
            ->and($reference->fresh()?->metadata)->toBe(['save_mode' => 'quiet']);

        $reference->voucher_id = (string) Str::uuid();
        expect(fn () => $reference->saveQuietly())->toThrow(InvalidArgumentException::class)
            ->and($second->table($reference->getTable())->where('voucher_id', $voucher->id)->count())->toBe(1);
    });
})->with(['usage', 'wallet']);

it('rolls back a voucher deletion veto without removing dependent records or invalidating the cache', function (): void {
    withVoucherDeletionConnections(function (Connection $first, Connection $second): void {
        $voucher = createVoucherForDeletionConcurrency();
        $usage = createVoucherDeletionReference('voucher_first', $voucher->id, 'usage');
        $wallet = createVoucherDeletionReference('voucher_first', $voucher->id, 'wallet');

        $cache = Mockery::mock(VoucherLookupInvalidation::class);
        $cache->shouldNotReceive('forgetIdentity');
        app()->instance(VoucherLookupInvalidation::class, $cache);

        Voucher::deleting(static function () use ($usage): bool {
            $usage->metadata = ['veto' => true];
            $usage->save();

            return false;
        });

        expect($voucher->delete())->toBeFalse()
            ->and($voucher->exists)->toBeTrue()
            ->and($first->transactionLevel())->toBe(0)
            ->and(Voucher::on('voucher_second')->whereKey($voucher->id)->exists())->toBeTrue()
            ->and($second->table($usage->getTable())->where('voucher_id', $voucher->id)->count())->toBe(1)
            ->and($usage->fresh()?->metadata)->not->toBe(['veto' => true])
            ->and($second->table($wallet->getTable())->where('voucher_id', $voucher->id)->count())->toBe(1);
    });
});

it('rejects a different connection instance masquerading as the named voucher connection', function (): void {
    withVoucherDeletionConnections(function (Connection $first, Connection $second): void {
        $voucher = createVoucherForDeletionConcurrency();
        $reference = createVoucherDeletionReference('voucher_first', $voucher->id, 'usage');
        $unresolved = clone $first;

        expect(fn () => app(DeleteVoucher::class)->purgeDeletedReferences($voucher->id, $unresolved))
            ->toThrow(LogicException::class, 'same resolved database connection')
            ->and($second->table($reference->getTable())->where('voucher_id', $voucher->id)->count())->toBe(1);
    });
});

it('rolls back voucher deletion and restores the model when dependent cleanup fails', function (): void {
    withVoucherDeletionConnections(function (Connection $first, Connection $second): void {
        $voucher = createVoucherForDeletionConcurrency();
        $usage = createVoucherDeletionReference('voucher_first', $voucher->id, 'usage');
        $wallet = createVoucherDeletionReference('voucher_first', $voucher->id, 'wallet');

        $cleanup = Mockery::mock(DeletedVoucherWalletCleanup::class);
        $cleanup->shouldReceive('purgeDeletedVoucher')
            ->once()
            ->with($voucher->id, 'voucher_first')
            ->andThrow(new RuntimeException('Dependent cleanup failed.'));
        app()->instance(DeletedVoucherWalletCleanup::class, $cleanup);

        $cache = Mockery::mock(VoucherLookupInvalidation::class);
        $cache->shouldNotReceive('forgetIdentity');
        app()->instance(VoucherLookupInvalidation::class, $cache);

        expect(fn () => $voucher->deleteQuietly())->toThrow(RuntimeException::class, 'Dependent cleanup failed.')
            ->and($voucher->exists)->toBeTrue()
            ->and($first->transactionLevel())->toBe(0)
            ->and(Voucher::on('voucher_second')->whereKey($voucher->id)->exists())->toBeTrue()
            ->and($second->table($usage->getTable())->where('voucher_id', $voucher->id)->count())->toBe(1)
            ->and($second->table($wallet->getTable())->where('voucher_id', $voucher->id)->count())->toBe(1);
    });
});

it('rejects direct row deletion even when the caller has locked the voucher', function (): void {
    withVoucherDeletionConnections(function (Connection $first, Connection $second): void {
        $voucher = createVoucherForDeletionConcurrency();
        $usage = createVoucherDeletionReference('voucher_first', $voucher->id, 'usage');

        $first->beginTransaction();
        $action = app(DeleteVoucher::class);
        $locked = $action->lockModelForDeletion($voucher) ?? throw new LogicException('Expected a locked voucher.');

        expect($locked)->toBeInstanceOf(Voucher::class)
            ->and(fn () => $action->deleteNativeRow($voucher, $locked))->toThrow(LogicException::class, 'native model lifecycle')
            ->and($voucher->exists)->toBeTrue()
            ->and(Voucher::on('voucher_first')->whereKey($voucher->id)->exists())->toBeTrue()
            ->and($first->table($usage->getTable())->where('voucher_id', $voucher->id)->count())->toBe(1);

        $first->rollBack();
    });
});

it('removes dependent rows before the native deleted event and retains bulk deletion protection', function (): void {
    withVoucherDeletionConnections(function (Connection $first, Connection $second): void {
        $voucher = createVoucherForDeletionConcurrency();
        $usage = createVoucherDeletionReference('voucher_first', $voucher->id, 'usage');
        $wallet = createVoucherDeletionReference('voucher_first', $voucher->id, 'wallet');

        expect(fn () => Voucher::query()->whereKey($voucher->id)->delete())->toThrow(LogicException::class)
            ->and(fn () => Voucher::query()->whereKey($voucher->id)->forceDelete())->toThrow(LogicException::class)
            ->and(fn () => Voucher::query()->truncate())->toThrow(LogicException::class);

        $deleted = false;

        Voucher::deleted(function (Voucher $model) use ($voucher, $usage, $wallet, $first, &$deleted): void {
            expect($model)->toBe($voucher)
                ->and($model->exists)->toBeFalse()
                ->and($first->table($usage->getTable())->where('voucher_id', $voucher->id)->exists())->toBeFalse()
                ->and($first->table($wallet->getTable())->where('voucher_id', $voucher->id)->exists())->toBeFalse();

            $deleted = true;
        });

        expect($voucher->delete())->toBeTrue()
            ->and($deleted)->toBeTrue()
            ->and(Voucher::on('voucher_second')->whereKey($voucher->id)->exists())->toBeFalse();
    });
});
