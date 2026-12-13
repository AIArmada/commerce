<?php

declare(strict_types=1);

use AIArmada\Signals\Support\AnalyticsExport;

it('escapes spreadsheet formulas and quotes but preserves negative numeric measurements', function (): void {
    $lines = iterator_to_array(AnalyticsExport::chunks(['rows' => [
        ['dimensions' => ['path' => '=SUM(1,2)'], 'value' => '-100'],
        ['dimensions' => ['path' => 'a"b'], 'value' => null],
    ], 'truncated' => false, 'currency' => null], 'csv'));

    expect($lines)->toBe(["\"path\",\"value\"\r\n", "\"'=SUM(1,2)\",\"-100\"\r\n", "\"a\"\"b\",\"\"\r\n"]);
});

it('preserves the analytical JSON result and rejects partial or unsupported exports', function (): void {
    $result = ['rows' => [['dimensions' => ['path' => '/content'], 'value' => null]], 'truncated' => false, 'currency' => 'MYR'];

    expect(implode('', iterator_to_array(AnalyticsExport::chunks($result, 'json'))))->toBe(json_encode($result, JSON_THROW_ON_ERROR))
        ->and(fn () => iterator_to_array(AnalyticsExport::chunks([...$result, 'truncated' => true], 'csv')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => iterator_to_array(AnalyticsExport::chunks($result, 'xlsx')))->toThrow(InvalidArgumentException::class);
});
