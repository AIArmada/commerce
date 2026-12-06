<?php

declare(strict_types=1);

use AIArmada\Vouchers\Exceptions\InvalidVoucherException;
use AIArmada\Vouchers\Exceptions\VoucherExpiredException;
use AIArmada\Vouchers\Exceptions\VoucherNotFoundException;
use AIArmada\Vouchers\Exceptions\VoucherUsageLimitException;

it('preserves typed voucher exceptions and their public messages', function (): void {
    foreach ([
        [InvalidVoucherException::notActive('TEST10'), InvalidVoucherException::class, "Voucher 'TEST10' is not active."],
        [InvalidVoucherException::notStarted('TEST10'), InvalidVoucherException::class, "Voucher 'TEST10' is not yet available."],
        [InvalidVoucherException::minCartValue('TEST10', '100.00'), InvalidVoucherException::class, "Voucher 'TEST10' requires a minimum cart value of 100.00."],
        [VoucherExpiredException::withCode('TEST10'), VoucherExpiredException::class, "Voucher 'TEST10' has expired."],
        [VoucherNotFoundException::withCode('TEST10'), VoucherNotFoundException::class, "Voucher with code 'TEST10' not found."],
        [VoucherUsageLimitException::globalLimit('TEST10'), VoucherUsageLimitException::class, "Voucher 'TEST10' has reached its usage limit."],
        [VoucherUsageLimitException::userLimit('TEST10'), VoucherUsageLimitException::class, "You have already used voucher 'TEST10' the maximum number of times."],
    ] as [$exception, $type, $message]) {
        expect($exception)->toBeInstanceOf($type)
            ->and($exception->getMessage())->toBe($message);
    }
});
