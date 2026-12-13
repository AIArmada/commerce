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
