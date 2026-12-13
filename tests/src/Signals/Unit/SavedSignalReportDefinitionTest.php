<?php

declare(strict_types=1);

use AIArmada\Signals\Support\SavedSignalReportDefinition;

it('accepts one canonical named settings object and rejects obsolete or unsupported shapes', function (): void {
    expect(SavedSignalReportDefinition::normalizeSettings('journey', ['breakdown_dimension' => 'device_type']))
        ->toBe(['breakdown_dimension' => 'device_type'])
        ->and(fn () => SavedSignalReportDefinition::normalizeSettings('journey', [
            ['key' => 'breakdown_dimension', 'value' => 'device_type'],
        ]))->toThrow(InvalidArgumentException::class, 'Saved report settings must be a named object.')
        ->and(fn () => SavedSignalReportDefinition::normalizeSettings('journey', [
            'breakdown_dimension' => 'device_type', 1 => 'invalid',
        ]))->toThrow(InvalidArgumentException::class, 'Saved report settings must be a named object.')
        ->and(fn () => SavedSignalReportDefinition::normalizeSettings('dashboard', []))->toThrow(InvalidArgumentException::class, 'Unsupported saved report type.')
        ->and(fn () => SavedSignalReportDefinition::normalizeSettings('page_view', ['comparison' => 'previous_period']))->toThrow(InvalidArgumentException::class, 'This saved report type does not accept settings.')
        ->and(SavedSignalReportDefinition::normalizeSettings('page_view', []))->toBeNull();
});
