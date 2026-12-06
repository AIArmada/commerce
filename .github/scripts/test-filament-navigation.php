<?php

declare(strict_types=1);

require __DIR__ . '/check-filament-navigation.php';

$sourceCases = [
    ['<?php class R { protected static ?string $navigationGroup = null; }', [1]],
    ['<?php class R { static protected string | UnitEnum | null $navigationGroup = null; }', [1]],
    ["<?php\nclass R { protected static\n string \$navigationGroup = 'A'; }", [3]],
    ['<?php class R { protected static ?string $other = null, $navigationGroup = null; }', [1]],
    ['<?php class P { protected ?string $navigationGroup = null; }', []],
    ['<?php class R { public static function getNavigationGroup(): ?string { return config("x.navigation.group"); } }', []],
    ['<?php class R { public static function f() { return static::$navigationGroup; } }', []],
    ['<?php class R { public static function f() { return static::getNavigationGroup(); } }', []],
    ['<?php // protected static $navigationGroup;', []],
    ['<?php $text = \'protected static $navigationGroup;\';', []],
];

$configCases = [
    ['<?php return ["navigation_group" => "Sales"];', [1]],
    ["<?php return [\n 'navigation_group' => 'Sales',\n];", [2]],
    ['<?php return array("navigation_group" => "Sales");', [1]],
    ['<?php return ["navigation" => ["group" => "Sales"]];', []],
    ['<?php return ["resources" => ["navigation_group" => ["venue" => null]]];', []],
    ['<?php return ["description" => "navigation_group"];', []],
    ['<?php return ["navigation" => ["group" => config("x")], "navigation_group" => "Sales"];', [1]],
    ['<?php return ["other" => fn () => ["navigation_group" => "Sales"]];', []],
    ['<?php return [/* "navigation_group" => null, */ "navigation" => []];', []],
];

foreach ([['staticNavigationGroupLines', $sourceCases], ['flatNavigationGroupLines', $configCases]] as [$scan, $cases]) {
    foreach ($cases as [$source, $expected]) {
        if ($scan($source) !== $expected) {
            throw new RuntimeException('Unexpected navigation lint result: ' . $source);
        }
    }
}

$nestedConfigCases = [
    ['<?php return ["navigation" => ["group" => "Sales"]];', true],
    ['<?php return array("navigation" => array("group" => null));', true],
    ['<?php return ["navigation" => ["group" => env("NAV", "Sales"), "sort" => 1]];', true],
    ['<?php $helper = fn () => ["navigation" => []]; return ["navigation" => ["group" => "Sales"]];', true],
    ['<?php return ["navigation_group" => "Sales"];', false],
    ['<?php return ["resources" => ["navigation" => ["group" => "Sales"]]];', false],
    ['<?php return ["navigation" => ["resources" => ["group" => "Sales"]]];', false],
    ['<?php return ["navigation" => ["settings_group" => "Settings"]];', false],
    ['<?php return ["navigation" => "Sales"];', false],
    ['<?php return ["navigation" => ["group" => "Sales", "group" => "Other"]];', false],
    ['<?php return ["navigation" => ["group" => "Sales"], "navigation" => []];', false],
    ['<?php return ["navigation" => ["group" => "Sales"] + $override];', false],
    ['<?php return ["navigation" => ["group" => "Sales"]] + $override;', false],
    ['<?php return $configuration;', false],
    ['<?php function helper() { return ["navigation" => ["group" => "Sales"]]; } return [];', false],
];

foreach ($nestedConfigCases as [$source, $valid]) {
    if ((navigationConfigErrors($source) === []) !== $valid) {
        throw new RuntimeException('Unexpected nested navigation config result: ' . $source);
    }
}

$fixtureRoot = sys_get_temp_dir() . '/commerce-navigation-' . bin2hex(random_bytes(8));
$membership = $fixtureRoot . '/filament-membership';
mkdir($membership, 0777, true);
try {
    if (canonicalNavigationConfig($membership) !== null
        || canonicalNavigationConfig($fixtureRoot . '/filament-example') !== $fixtureRoot . '/filament-example/config/filament-example.php') {
        throw new RuntimeException('Unexpected navigation config requirement.');
    }
    mkdir($membership . '/config');
    if (canonicalNavigationConfig($membership) !== $membership . '/config/filament-membership.php') {
        throw new RuntimeException('Membership config must be checked when introduced.');
    }
} finally {
    rmdir($membership . '/config');
    rmdir($membership);
    rmdir($fixtureRoot);
}

fwrite(STDOUT, sprintf("%d navigation policy fixture checks passed.\n", count($sourceCases) + count($configCases) + count($nestedConfigCases) + 3));
