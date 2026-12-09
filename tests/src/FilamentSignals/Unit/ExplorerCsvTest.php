<?php

declare(strict_types=1);

use AIArmada\FilamentSignals\Features\Reporting\Support\ExplorerCsv;

it('escapes spreadsheet formulas and quotes but preserves negative numeric measurements', function (): void {
    $lines = iterator_to_array(ExplorerCsv::lines([
        ['dimensions' => ['path' => '=SUM(1,2)'], 'value' => '-100'],
        ['dimensions' => ['path' => 'a"b'], 'value' => null],
    ]));

    expect($lines)->toBe(["\"path\",\"value\"\r\n", "\"'=SUM(1,2)\",\"-100\"\r\n", "\"a\"\"b\",\"\"\r\n"]);
});
