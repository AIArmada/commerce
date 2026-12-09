<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Features\Lifecycle\Persistence;

use AIArmada\Vouchers\Features\Lifecycle\Actions\DeleteVoucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use LogicException;

abstract class VoucherDeletionModel extends Model
{
    public function delete(): ?bool
    {
        if (! $this instanceof Voucher) {
            throw new LogicException('Voucher deletion requires a voucher model.');
        }

        return app(DeleteVoucher::class)->deleteModel($this, fn (): ?bool => parent::delete());
    }

    protected function performDeleteOnModel(): void
    {
        $voucherId = $this->getRawOriginal($this->getKeyName());

        if (! is_string($voucherId) || $voucherId !== $this->getKey()) {
            throw new AuthorizationException('Invalid voucher deletion identity.');
        }

        $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->delete();

        app(DeleteVoucher::class)->purgeDeletedReferences($voucherId, $this->getConnection());

        $this->exists = false;
    }
}
