<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Features\Lifecycle\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherDeletion;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherReferenceLock;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Wallet\Api\DeletedVoucherWalletCleanup;
use Illuminate\Database\Connection;
use LogicException;
use RuntimeException;

final readonly class DeleteVoucher implements VoucherDeletion
{
    public function __construct(
        private VoucherReferenceLock $referenceLock,
        private DeletedVoucherWalletCleanup $walletCleanup,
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

    private function deleteLocked(string $voucherId): bool
    {
        $locked = OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled
            ? OwnerWriteGuard::findOrFailForOwner(Voucher::class, $voucherId, lockForUpdate: true)
            : Voucher::query()->whereKey($voucherId)->lockForUpdate()->first();

        return $locked instanceof Voucher && $locked->delete() === true;
    }
}
