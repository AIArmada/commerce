<?php

declare(strict_types=1);

use AIArmada\Signals\Support\SavedSignalReportDefinition;

it('filters only settings keys that PHP coerces to integer array keys', function (): void {
    $settings = [
        ['key' => '1', 'value' => 'discard'],
        ['key' => '01', 'value' => 'leading-zero'],
        ['key' => '-0', 'value' => 'negative-zero'],
        ['key' => '+1', 'value' => 'explicit-plus'],
    ];

    expect(SavedSignalReportDefinition::normalizeSettings('dashboard', $settings))->toBe([
        '01' => 'leading-zero',
        '-0' => 'negative-zero',
        '+1' => 'explicit-plus',
    ]);
});
