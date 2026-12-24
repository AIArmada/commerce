<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;

uses(FilamentSignalsTestCase::class);

it('renders publishable scroll milestones without representing suppressed groups as zero', function (): void {
    $result = ['truncated' => false, 'rows' => [
        ['dimensions' => ['scroll_depth' => '25'], 'value' => '18'],
        ['dimensions' => ['scroll_depth' => '75'], 'value' => '6'],
    ]];

    $html = view('filament-signals::partials.explorer-breakdown', ['result' => $result])->render();

    expect($html)->toContain('Scroll depth distribution', '25%', '50%', '75%', '100%', '18', 'Not shown')
        ->and(mb_substr_count($html, 'Not shown'))->toBe(2);

    $custom = ['truncated' => false, 'rows' => [
        ['dimensions' => ['scroll_depth' => '10'], 'value' => '4'],
        ['dimensions' => ['scroll_depth' => '90'], 'value' => '2'],
    ]];
    expect(view('filament-signals::partials.explorer-breakdown', ['result' => $custom])->render())->toContain('10%', '90%', '4', '2');

    $result['truncated'] = true;
    expect(view('filament-signals::partials.explorer-breakdown', ['result' => $result])->render())->not->toContain('Scroll depth distribution');
});

it('keeps exact signed report values visible and leaves click grids to the dedicated renderer', function (): void {
    $result = ['truncated' => false, 'rows' => [
        ['dimensions' => ['event_name' => 'custom.refund'], 'value' => '-123.456'],
        ['dimensions' => ['event_name' => 'custom.sale'], 'value' => '321.123'],
    ]];

    $html = view('filament-signals::partials.explorer-breakdown', ['result' => $result])->render();
    expect($html)->toContain('Metric breakdown chart', '-123.456', '321.123', 'custom.refund');

    $result['rows'] = [['dimensions' => ['heatmap_cell' => '8'], 'value' => '12']];
    expect(view('filament-signals::partials.explorer-breakdown', ['result' => $result])->render())->not->toContain('Metric breakdown chart');
});

it('renders dynamic cohort suppression copy in the click distribution partial', function (): void {
    $result = ['truncated' => false, 'rows' => [
        ['dimensions' => ['heatmap_cell' => '8'], 'value' => '12'],
    ]];

    config()->set('signals.reporting.privacy.min_cohort_size', 5);
    config()->set('signals.reporting.privacy.suppression_scope', 'sensitive');
    expect(view('filament-signals::partials.analytics-visualization', ['result' => $result])->render())
        ->toContain('at least 5 distinct actors (suppression scope: sensitive)')
        ->not->toContain('five distinct currently consenting');

    config()->set('signals.reporting.privacy.min_cohort_size', 1);
    config()->set('signals.reporting.privacy.suppression_scope', 'exports');
    expect(view('filament-signals::partials.click-distribution', ['result' => $result])->render())
        ->toContain('at least 1 distinct actor (suppression scope: exports)');

    config()->set('signals.reporting.privacy.min_cohort_size', 0);
    config()->set('signals.reporting.privacy.suppression_scope', 'all_breakdowns');
    expect(view('filament-signals::partials.click-distribution', ['result' => $result])->render())
        ->toContain('cohort suppression is disabled');
});
