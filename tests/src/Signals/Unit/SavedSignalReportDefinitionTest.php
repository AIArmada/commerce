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

it('rejects invalid funnel windows without truncating or silently removing them', function (): void {
    foreach (['0', '-1', '1.5', '45minutes', true, 2.0, []] as $invalid) {
        expect(fn () => SavedSignalReportDefinition::normalizeSettings('conversion_funnel', ['step_window_minutes' => $invalid]))
            ->toThrow(InvalidArgumentException::class, 'Invalid funnel step window.')
            ->and(fn () => SavedSignalReportDefinition::normalizeSettings('conversion_funnel', ['conversion_window_minutes' => $invalid]))
            ->toThrow(InvalidArgumentException::class, 'Invalid funnel conversion window.');
    }

    expect(SavedSignalReportDefinition::stepWindowMinutes(['step_window_minutes' => '45']))->toBe(45)
        ->and(SavedSignalReportDefinition::stepWindowMinutes(['step_window_minutes' => null]))->toBeNull()
        ->and(SavedSignalReportDefinition::conversionWindowMinutes(['conversion_window_minutes' => 45]))->toBe(45);
});

it('rejects invalid report dimensions and attribution models instead of changing the requested calculation', function (): void {
    foreach (['unknown', [], true] as $invalid) {
        expect(fn () => SavedSignalReportDefinition::normalizeSettings('journey', ['breakdown_dimension' => $invalid]))
            ->toThrow(InvalidArgumentException::class, 'Invalid journey breakdown dimension.')
            ->and(fn () => SavedSignalReportDefinition::normalizeSettings('content_performance', ['breakdown_dimension' => $invalid]))
            ->toThrow(InvalidArgumentException::class, 'Invalid content breakdown dimension.')
            ->and(fn () => SavedSignalReportDefinition::attributionModel(['attribution_model' => $invalid]))
            ->toThrow(InvalidArgumentException::class, 'Invalid attribution model.');
    }

    expect(SavedSignalReportDefinition::journeyBreakdownDimension(null))->toBe('path_pair')
        ->and(SavedSignalReportDefinition::contentBreakdownDimension(null))->toBe('path')
        ->and(SavedSignalReportDefinition::attributionModel(null))->toBe('event');
});

it('rejects non-string saved date filter values as domain validation failures', function (): void {
    expect(fn () => SavedSignalReportDefinition::normalizeFilters([['key' => ['date_from'], 'value' => '2026-12-01']]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => SavedSignalReportDefinition::normalizeFilters([['key' => 'date_from', 'value' => ['2026-12-01']]]))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects obsolete path shorthand and malformed funnel predicates', function (): void {
    $step = ['label' => 'Viewed', 'step_type' => 'conditions', 'event_name' => 'page_view'];
    $condition = ['field' => 'path', 'operator' => 'equals', 'value' => '/products'];

    expect(fn () => SavedSignalReportDefinition::funnelSteps(['funnel_steps' => [[...$step, 'path_value' => '/products']]]))
        ->toThrow(InvalidArgumentException::class, 'Funnel path matching requires a canonical condition.')
        ->and(fn () => SavedSignalReportDefinition::funnelSteps(['funnel_steps' => [[...$step, 'conditions' => 'invalid']]]))
        ->toThrow(InvalidArgumentException::class, 'Funnel conditions must be an array.')
        ->and(fn () => SavedSignalReportDefinition::funnelSteps(['funnel_steps' => [[...$step, 'condition_match_type' => 'invalid']]]))
        ->toThrow(InvalidArgumentException::class, 'Invalid funnel step condition matching or optional flag.')
        ->and(fn () => SavedSignalReportDefinition::funnelSteps(['funnel_steps' => [[...$step, 'optional' => 'invalid']]]))
        ->toThrow(InvalidArgumentException::class, 'Invalid funnel step condition matching or optional flag.')
        ->and(fn () => SavedSignalReportDefinition::funnelSteps(['funnel_steps' => [[...$step, 'label' => ['invalid']]]]))
        ->toThrow(InvalidArgumentException::class, 'Funnel step fields must be strings.')
        ->and(SavedSignalReportDefinition::funnelSteps(['funnel_steps' => [[...$step, 'conditions' => [$condition]]]])[0]['conditions'])
        ->toBe([$condition]);
});
