<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('preserves sequential guard short-circuit when later vouchers symbols would throw on autoload', function (): void {
    $root = dirname(__DIR__, 4);
    $target = $root . '/packages/rewards/src/Drivers/VouchersRewardBenefitCouponFulfillment.php';

    $probe = <<<'PHP'
<?php
declare(strict_types=1);
spl_autoload_register(static function (string $class): void {
    if ($class === 'AIArmada\\Rewards\\Contracts\\RewardBenefitCouponFulfillment') {
        eval('namespace AIArmada\\Rewards\\Contracts; interface RewardBenefitCouponFulfillment {}');
        return;
    }
    if ($class === 'AIArmada\\Rewards\\Data\\RewardCouponGrant') {
        eval('namespace AIArmada\\Rewards\\Data; final class RewardCouponGrant {}');
        return;
    }
    if (in_array($class, [
        'AIArmada\\Vouchers\\Features\\Lifecycle\\Models\\VoucherUsage',
        'AIArmada\\Vouchers\\Exceptions\\VoucherNotFoundException',
    ], true)) {
        throw new RuntimeException('autoload boom for '.$class);
    }
});
eval('namespace AIArmada\\Vouchers\\Exceptions; final class InvalidVoucherException extends \\Exception {}');
require $argv[1];
$obj = new AIArmada\Rewards\Drivers\VouchersRewardBenefitCouponFulfillment;
$failures = 0;
try {
    $obj->assertCanonicalUsage(new AIArmada\Rewards\Data\RewardCouponGrant, []);
    echo "FAIL assertCanonicalUsage: no exception\n";
    $failures++;
} catch (InvalidArgumentException $e) {
    echo "PASS assertCanonicalUsage InvalidArgumentException: ".$e->getMessage()."\n";
} catch (Throwable $e) {
    echo "FAIL assertCanonicalUsage wrong throwable ".get_class($e).": ".$e->getMessage()."\n";
    $failures++;
}
$m = new ReflectionMethod($obj, 'isVoucherRejection');
try {
    $result = $m->invoke($obj, new AIArmada\Vouchers\Exceptions\InvalidVoucherException('x'));
    echo ($result === true ? 'PASS' : 'FAIL').' isVoucherRejection returned '.var_export($result, true)."\n";
    if ($result !== true) {
        $failures++;
    }
} catch (Throwable $e) {
    echo "FAIL isVoucherRejection wrong throwable ".get_class($e).": ".$e->getMessage()."\n";
    $failures++;
}
exit($failures === 0 ? 0 : 1);
PHP;

    $script = tempnam(sys_get_temp_dir(), 'rewards-guard-probe-');
    expect($script)->not->toBeFalse();

    try {
        file_put_contents($script, $probe);
        $process = new Process([PHP_BINARY, $script, $target]);
        $process->setTimeout(60);
        $process->run();

        expect($process->isSuccessful())
            ->toBeTrue("Guard short-circuit probe failed:\n" . $process->getOutput() . $process->getErrorOutput());
    } finally {
        if (is_file($script)) {
            unlink($script);
        }
    }
});
