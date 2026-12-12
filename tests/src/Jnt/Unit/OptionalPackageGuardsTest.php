<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('loads optional JNT integration files safely when shipping and cart interfaces are absent', function (): void {
    $root = dirname(__DIR__, 4);

    $harness = <<<'PHP'
<?php
declare(strict_types=1);
namespace AIArmada\Jnt\Drivers {
    function interface_exists(string $interface, bool $autoload = true): bool { return true; }
}
namespace AIArmada\Jnt\EntryPoints\Cart {
    function interface_exists(string $interface, bool $autoload = true): bool { return true; }
}
namespace {
    $targets = [
        'driver' => ['packages/jnt/src/Drivers/JntShippingDriver.php', 'AIArmada\\Jnt\\Drivers\\JntShippingDriver', 'AIArmada\\Shipping\\Contracts', 'ShippingDriverInterface'],
        'calculator' => ['packages/jnt/src/EntryPoints/Cart/JntShippingCalculator.php', 'AIArmada\\Jnt\\EntryPoints\\Cart\\JntShippingCalculator', 'AIArmada\\Cart\\Runtime', 'ConditionProviderInterface'],
        'mapper' => ['packages/jnt/src/Drivers/JntShippingStatusMapper.php', 'AIArmada\\Jnt\\Drivers\\JntShippingStatusMapper', 'AIArmada\\Shipping\\Contracts', 'StatusMapperInterface'],
    ];
    $argv = $GLOBALS['argv'] ?? [];
    if (($argv[1] ?? null) === '--child') {
        [$file, $class, $namespace, $name] = $targets[(string) $argv[2]];
        if ($argv[3] === 'present') {
            eval('namespace '.$namespace.'; interface '.$name.' {}');
        }
        require $argv[4].'/'.$file;
        echo 'declared='.(class_exists($class, false) ? 'yes' : 'no').PHP_EOL;
        return;
    }
    $root = (string) $argv[1];
    $failures = 0;
    foreach (array_keys($targets) as $key) {
        foreach (['absent', 'present'] as $variant) {
            $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' --child '.escapeshellarg($key).' '.escapeshellarg($variant).' '.escapeshellarg($root).' 2>&1';
            $outputLines = [];
            $exitCode = 0;
            exec($command, $outputLines, $exitCode);
            $output = implode("\n", $outputLines);
            $expected = $variant === 'present' ? 'declared=yes' : 'declared=no';
            $pass = $exitCode === 0 && str_contains($output, $expected);
            if (! $pass) {
                $failures++;
                echo $variant.'-'.$key.': '.$output.PHP_EOL;
            }
        }
    }
    exit($failures === 0 ? 0 : 1);
}
PHP;

    $probe = tempnam(sys_get_temp_dir(), 'jnt-optional-guards-');
    expect($probe)->not->toBeFalse();

    try {
        file_put_contents($probe, $harness);
        $process = new Process([PHP_BINARY, $probe, $root]);
        $process->setTimeout(120);
        $process->run();

        expect($process->isSuccessful())
            ->toBeTrue("Optional-package guard probe failed:\n" . $process->getOutput() . $process->getErrorOutput());
    } finally {
        if (is_file($probe)) {
            unlink($probe);
        }
    }
});
