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

fwrite(STDOUT, sprintf("%d navigation policy fixture checks passed.\n", count($sourceCases) + count($configCases)));
