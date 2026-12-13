<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;
use AIArmada\FilamentSignals\Features\Reporting\Support\ExplorerPresets;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;

uses(FilamentSignalsTestCase::class);

it('compiles every guided report using the canonical analytics query', function (): void {
    foreach (ExplorerPresets::availableOptions() as $preset => $label) {
        $settings = ExplorerPresets::settings($preset);
        expect($settings)->not->toBeNull()
            ->and(AnalyticsQuery::fromSettings('2026-11-01', '2026-11-30', null, null, $settings)->settings())->toHaveKey('metric')
            ->and($label)->not->toBe('');
    }

    config()->set('signals.features.monetary.enabled', false);
    expect(ExplorerPresets::availableOptions())->not->toHaveKey('net-revenue')
        ->and(ExplorerPresets::settings('unknown'))->toBeNull();
});

it('shows scalar results and preserves missing dates as gaps', function (): void {
    $result = ['truncated' => false, 'rows' => [['dimensions' => [], 'value' => '42']]];
    expect(view('filament-signals::partials.analytics-visualization', ['result' => $result])->render())->toContain('All matching observations', '42');

    $result['rows'] = [
        ['dimensions' => ['day' => '2026-11-03'], 'value' => '8'],
        ['dimensions' => ['day' => '2026-11-01'], 'value' => '2'],
    ];
    $html = view('filament-signals::partials.analytics-visualization', ['result' => $result])->render();
    expect($html)->toContain('Daily metric trend', 'Missing values are gaps', '2026-11-01', '2026-11-03')
        ->and(mb_substr_count($html, '<circle'))->toBe(2)
        ->and(mb_substr_count($html, '<line'))->toBe(1);

    $result['truncated'] = true;
    expect(view('filament-signals::partials.analytics-visualization', ['result' => $result])->render())->not->toContain('Daily metric trend');
});
