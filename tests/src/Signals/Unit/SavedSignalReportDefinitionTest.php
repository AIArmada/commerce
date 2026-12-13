<?php

declare(strict_types=1);

use AIArmada\Signals\Support\SavedSignalReportDefinition;

it('accepts one canonical named settings object and rejects obsolete or unsupported shapes', function (): void {
    expect(SavedSignalReportDefinition::normalizeSettings('acquisition', ['attribution_model' => 'last_touch']))
        ->toBe(['attribution_model' => 'last_touch', 'lookback_days' => 30, 'conversion_event_name' => 'order.paid'])
        ->and(fn () => SavedSignalReportDefinition::normalizeSettings('acquisition', [
            ['key' => 'attribution_model', 'value' => 'last_touch'],
        ]))->toThrow(InvalidArgumentException::class, 'Saved report settings must be a named object.')
        ->and(fn () => SavedSignalReportDefinition::normalizeSettings('acquisition', [
            'attribution_model' => 'last_touch', 1 => 'invalid',
        ]))->toThrow(InvalidArgumentException::class, 'Saved report settings must be a named object.')
        ->and(fn () => SavedSignalReportDefinition::normalizeSettings('dashboard', []))->toThrow(InvalidArgumentException::class, 'Unsupported saved report type.')
        ->and(fn () => SavedSignalReportDefinition::normalizeSettings('page_view', ['comparison' => 'previous_period']))->toThrow(InvalidArgumentException::class, 'This saved report type does not accept settings.')
        ->and(SavedSignalReportDefinition::normalizeSettings('page_view', []))->toBeNull();
});
