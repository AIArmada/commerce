<?php

declare(strict_types=1);

use AIArmada\Vouchers\Features\Lifecycle\States\Active;
use AIArmada\Vouchers\Features\Lifecycle\States\Depleted;
use AIArmada\Vouchers\Features\Lifecycle\States\Expired;
use AIArmada\Vouchers\Features\Lifecycle\States\Paused;
use AIArmada\Vouchers\Features\Lifecycle\States\VoucherStatus;

it('preserves voucher status labels, descriptions and usability', function (): void {
    foreach ([
        [Active::class, 'Active', 'Voucher can be used', true],
        [Paused::class, 'Paused', 'Voucher temporarily disabled', false],
        [Expired::class, 'Expired', 'Voucher past expiry date', false],
        [Depleted::class, 'Depleted', 'Voucher usage limit reached', false],
    ] as [$class, $label, $description, $usable]) {
        $status = VoucherStatus::fromString($class);

        expect($status->label())->toBe($label)
            ->and($status->description())->toBe($description)
            ->and($status->canBeUsed())->toBe($usable);
    }
});
