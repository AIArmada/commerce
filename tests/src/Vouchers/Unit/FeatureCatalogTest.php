<?php

declare(strict_types=1);

use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Wallet\Models\VoucherWallet;
use AIArmada\Vouchers\Platform\FeatureCatalog;

it('loads concrete native lifecycle writers into their declared table resources', function (): void {
    $root = dirname(__DIR__, 4) . '/packages/vouchers';
    $catalog = FeatureCatalog::scan($root, 'AIArmada\\Vouchers');

    expect($catalog['writes'][Voucher::class])->toBe(['table:vouchers'])
        ->and($catalog['writes'][VoucherUsage::class])->toBe(['table:voucher_usage'])
        ->and($catalog['writes'][VoucherWallet::class])->toBe(['table:voucher_wallets'])
        ->and($catalog['features']['Lifecycle'])->toBe($root . '/src/Features/Lifecycle');
});
