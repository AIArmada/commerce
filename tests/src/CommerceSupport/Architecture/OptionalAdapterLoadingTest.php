<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('does not load an optional adapter when its contract package is absent', function (string $file, string $class): void {
    $root = dirname(__DIR__, 4);
    $process = new Process([
        PHP_BINARY,
        '-n',
        '-r',
        'require $argv[1]; exit(class_exists($argv[2], false) ? 1 : 0);',
        $root . '/packages/' . $file,
        $class,
    ]);

    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
})->with([
    ['affiliates/src/Cart/AffiliateDiscountConditionProvider.php', 'AIArmada\\Affiliates\\Cart\\AffiliateDiscountConditionProvider'],
    ['affiliates/src/Features/Attribution/Extensions/AffiliateLinkGate.php', 'AIArmada\\Affiliates\\Features\\Attribution\\Extensions\\AffiliateLinkGate'],
    ['cashier/src/Support/CartManagerWithPayment.php', 'AIArmada\\Cashier\\Support\\CartManagerWithPayment'],
    ['referrals/src/Support/ReferralAffiliateAwardPolicy.php', 'AIArmada\\Referrals\\Support\\ReferralAffiliateAwardPolicy'],
    ['vouchers/src/Features/Lifecycle/Actions/IssueAffiliateVoucher.php', 'AIArmada\\Vouchers\\Features\\Lifecycle\\Actions\\IssueAffiliateVoucher'],
    ['vouchers/src/Features/Lifecycle/Extensions/VoucherAffiliateRemovalGuard.php', 'AIArmada\\Vouchers\\Features\\Lifecycle\\Extensions\\VoucherAffiliateRemovalGuard'],
    ['jnt/src/Drivers/JntShippingStatusMapper.php', 'AIArmada\\Jnt\\Drivers\\JntShippingStatusMapper'],
]);

it('resolves the native JNT status strategy without a shipping package', function (): void {
    $root = dirname(__DIR__, 4);
    $probe = <<<'PHP'
        require $argv[1] . '/Contracts/StatusMappingStrategyInterface.php';
        require $argv[1] . '/Enums/ScanTypeCode.php';
        require $argv[1] . '/Data/TrackingStatus.php';
        require $argv[1] . '/Features/Tracking/Support/JntStatusMapper.php';
        require $argv[1] . '/Support/StatusMappingStrategyRegistry.php';

        $registry = new AIArmada\Jnt\Support\StatusMappingStrategyRegistry;
        $registry->register(new AIArmada\Jnt\Features\Tracking\Support\JntStatusMapper);

        exit($registry->get('jnt')->resolve('100') === AIArmada\Jnt\Data\TrackingStatus::Delivered ? 0 : 1);
        PHP;

    $process = new Process([PHP_BINARY, '-n', '-r', $probe, $root . '/packages/jnt/src']);

    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
});
