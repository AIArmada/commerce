<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Features\Lifecycle\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherDeletion;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherLookupInvalidation;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherReferenceLock;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Wallet\Api\DeletedVoucherWalletCleanup;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use LogicException;
use RuntimeException;

final readonly class DeleteVoucher implements VoucherDeletion
{
    public function __construct(
        private VoucherReferenceLock $referenceLock,
        private DeletedVoucherWalletCleanup $walletCleanup,
        private VoucherLookupInvalidation $lookupInvalidation,
    ) {}

    public function purgeDeletedReferences(string $voucherId, Connection $connection): void
    {
        $connectionName = $connection->getName() ?? throw new LogicException('Voucher requires a named connection.');
        if ($connection !== (new Voucher)->setConnection($connectionName)->getConnection()) {
            throw new LogicException('Voucher cleanup requires the same resolved database connection.');
        }

        $this->referenceLock->assertAbsent($voucherId, $connectionName);

        $connection->table((new VoucherUsage)->getTable())
            ->where('voucher_id', $voucherId)
            ->delete();

        $this->walletCleanup->purgeDeletedVoucher($voucherId, $connectionName);
    }

    public function lockModelForDeletion(Voucher $voucher): ?Voucher
    {
        $connection = $voucher->getConnection();
        $voucherId = $voucher->getKey();

        if (! $voucher->exists || ! is_string($voucherId) || $voucherId !== $voucher->getRawOriginal($voucher->getKeyName())) {
            throw new AuthorizationException('Invalid voucher deletion identity.');
        }

        $ownerScoped = OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled;

        if ($ownerScoped && $connection !== (new Voucher)->getConnection()) {
            throw new AuthorizationException('Voucher connection differs from the owner write connection.');
        }

        if ($connection->transactionLevel() < 1) {
            throw new LogicException('Voucher deletion requires an active transaction.');
        }

        return $ownerScoped
            ? OwnerWriteGuard::findOrFailForOwner(Voucher::class, $voucherId, lockForUpdate: true)
            : Voucher::on($voucher->getConnectionName())->whereKey($voucherId)->lockForUpdate()->first();
    }

    public function deleteNativeRow(Voucher $voucher, Voucher $locked): void
    {
        $voucher->consumeNativeDeletionPermit($locked);
        $connection = $voucher->getConnection();
        $voucherId = $voucher->getKey();

        if (! is_string($voucherId) || $voucherId !== $locked->getKey() || $voucherId !== $voucher->getRawOriginal($voucher->getKeyName())
            || $locked->getConnection() !== $connection || $connection->transactionLevel() < 1) {
            throw new AuthorizationException('Invalid voucher deletion identity.');
        }

        $deleted = $connection->table($voucher->getTable())->where($voucher->getKeyName(), $voucherId)->delete();

        if ($deleted !== 1) {
            throw new LogicException('Native voucher deletion did not delete the locked row.');
        }

        $this->purgeDeletedReferences($voucherId, $connection);
    }

    public function completeModelDeletion(Voucher $voucher, Voucher $locked): void
    {
        $connection = $voucher->getConnection();
        $voucherId = $locked->getKey();

        if (! is_string($voucherId) || $voucherId !== $voucher->getKey() || $locked->getConnection() !== $connection) {
            throw new AuthorizationException('Invalid voucher deletion identity.');
        }

        $connectionName = $connection->getName() ?? throw new LogicException('Voucher requires a named connection.');

        $this->assertDeleted($voucher, $voucherId, $connectionName);

        $code = $locked->code;
        $ownerType = $locked->owner_type;
        $ownerId = $locked->owner_id === null ? null : (string) $locked->owner_id;

        $connection->afterCommit(function () use ($code, $ownerType, $ownerId, $connectionName): void {
            $this->lookupInvalidation->forgetIdentity($code, $ownerType, $ownerId, $connectionName);
        });
    }

    public function handle(string $voucherId): bool
    {
        return (new Voucher)->getConnection()->transaction(fn (): bool => $this->deleteLocked($voucherId));
    }

    /** @param list<string> $voucherIds */
    public function handleMany(array $voucherIds): void
    {
        if ($voucherIds === []) {
            return;
        }

        $voucherIds = array_values(array_unique($voucherIds));
        sort($voucherIds, SORT_STRING);

        (new Voucher)->getConnection()->transaction(function () use ($voucherIds): void {
            foreach ($voucherIds as $voucherId) {
                if (! $this->deleteLocked($voucherId)) {
                    throw new RuntimeException('Unable to delete voucher in the selected batch.');
                }
            }
        });
    }

    private function assertDeleted(Voucher $voucher, string $voucherId, string $connectionName): void
    {
        if ($voucher->exists) {
            throw new LogicException('Native voucher deletion did not mark the model as deleted.');
        }

        $this->referenceLock->assertAbsent($voucherId, $connectionName);
    }

    private function deleteLocked(string $voucherId): bool
    {
        $locked = OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled
            ? OwnerWriteGuard::findOrFailForOwner(Voucher::class, $voucherId, lockForUpdate: true)
            : Voucher::query()->whereKey($voucherId)->lockForUpdate()->first();

        return $locked instanceof Voucher && $locked->delete() === true;
    }
}
