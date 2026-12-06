<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Features\Lifecycle\Persistence;

use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

abstract class VoucherUsagePersistenceModel extends Model
{
    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        $voucherId = $this->getAttribute('voucher_id');

        if (! is_string($voucherId) || $voucherId === '') {
            throw new InvalidArgumentException('Voucher usage requires a voucher identity.');
        }

        if ($this->exists && $this->isDirty('voucher_id')) {
            throw new InvalidArgumentException('Voucher usage cannot change its voucher identity.');
        }

        return $this->getConnection()->transaction(function () use ($options, $voucherId): bool {
            $voucher = (new Voucher)->setConnection($this->getConnectionName());

            $parent = $this->getConnection()->table($voucher->getTable())
                ->where('id', $voucherId)
                ->lockForUpdate()
                ->first(['id']);

            if ($parent === null) {
                throw (new ModelNotFoundException)->setModel(Voucher::class, [$voucherId]);
            }

            return parent::save($options);
        });
    }
}
