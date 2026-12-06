<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Features\Lifecycle\Persistence;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherLookupInvalidation;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Wallet\Api\DeletedVoucherWalletCleanup;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Throwable;

abstract class VoucherDeletionModel extends Model
{
    public function delete(): ?bool
    {
        if (! $this->exists) {
            return null;
        }

        $connection = $this->getConnection();
        $voucherId = $this->getKey();

        if (! is_string($voucherId) || $voucherId !== $this->getRawOriginal($this->getKeyName())) {
            throw new AuthorizationException('Invalid voucher deletion identity.');
        }

        $ownerScoped = OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled;

        if ($ownerScoped && $connection !== (new Voucher)->getConnection()) {
            throw new AuthorizationException('Voucher connection differs from the owner write connection.');
        }

        $connection->beginTransaction();

        try {
            $locked = $ownerScoped
                ? OwnerWriteGuard::findOrFailForOwner(Voucher::class, $voucherId, lockForUpdate: true)
                : Voucher::on($this->getConnectionName())->whereKey($voucherId)->lockForUpdate()->first();

            if (! $locked instanceof Voucher) {
                $connection->rollBack();

                return false;
            }

            $deleted = parent::delete();

            if ($deleted !== true) {
                $connection->rollBack();

                return $deleted;
            }

            app(VoucherLookupInvalidation::class)->forgetIdentity(
                $locked->code,
                $locked->owner_type,
                $locked->owner_id === null ? null : (string) $locked->owner_id,
                $connection->getName() ?? throw new LogicException('Voucher requires a named connection.'),
            );

            $connection->commit();

            return true;
        } catch (Throwable $exception) {
            $connection->rollBack();
            $this->exists = true;

            throw $exception;
        }
    }

    protected function performDeleteOnModel(): void
    {
        $voucherId = $this->getRawOriginal($this->getKeyName());

        if (! is_string($voucherId) || $voucherId !== $this->getKey()) {
            throw new AuthorizationException('Invalid voucher deletion identity.');
        }

        $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->delete();

        $this->getConnection()
            ->table((new VoucherUsage)->getTable())
            ->where('voucher_id', $voucherId)
            ->delete();

        app(DeletedVoucherWalletCleanup::class)->purgeDeletedVoucher(
            $voucherId,
            $this->getConnection()->getName() ?? throw new LogicException('Voucher requires a named connection.'),
        );

        $this->exists = false;
    }
}
