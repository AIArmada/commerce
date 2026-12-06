<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Wallet\Models\VoucherWallet;
use OwenIt\Auditing\Contracts\Auditable;

it('registers auditing and activity logging on voucher models', function (): void {
    foreach ([Voucher::class, VoucherWallet::class, VoucherUsage::class] as $model) {
        $traits = class_uses_recursive($model);

        expect($traits)->toContain(HasCommerceAudit::class, LogsCommerceActivity::class)
            ->and(is_subclass_of($model, Auditable::class))->toBeTrue();
    }
});
