<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Actions;

use AIArmada\Vouchers\Concerns\QueriesVouchers;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Events\VoucherExpired;
use AIArmada\Vouchers\Exceptions\InvalidVoucherException;
use AIArmada\Vouchers\Exceptions\VoucherNotFoundException;
use AIArmada\Vouchers\Models\VoucherUsage;
use AIArmada\Vouchers\States\Expired;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Revoke an unused voucher.
 *
 * The voucher row is the serialization point for both usage and revocation:
 * RecordVoucherUsage locks the same row before writing a usage, so a revoke
 * either observes the usage and refuses, or expires the voucher first and
 * the concurrent usage is refused. Expiry is idempotent for replay.
 */
final class RevokeVoucher
{
    use AsAction;
    use QueriesVouchers;

    public function handle(string $code): void
    {
        DB::transaction(function () use ($code): void {
            $voucher = $this->voucherQuery()
                ->where('code', $this->normalizeCode($code))
                ->lockForUpdate()
                ->first();

            if (! $voucher) {
                throw VoucherNotFoundException::withCode($code);
            }

            if ($voucher->status instanceof Expired) {
                return;
            }

            if (VoucherUsage::query()->where('voucher_id', $voucher->getKey())->exists()) {
                throw InvalidVoucherException::alreadyUsed($voucher->code);
            }

            if ($voucher->expires_at === null) {
                $voucher->expires_at = CarbonImmutable::now();
            }

            $voucher->status->transitionTo(Expired::class);
            $voucher->save();

            event(new VoucherExpired(VoucherData::fromModel($voucher)));
        });
    }
}
