<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;

uses(FilamentSignalsTestCase::class);

it('renders generic metric breakdown bars with exact signed values and suppressed placeholders', function (): void {
    $result = ['truncated' => false, 'rows' => [
        ['dimensions' => ['event_name' => 'custom.refund'], 'value' => '-123.456'],
        ['dimensions' => ['event_name' => 'custom.sale'], 'value' => '321.123'],
        ['dimensions' => ['event_name' => 'custom.suppressed'], 'value' => null],
    ]];

    $html = view('filament-signals::partials.explorer-breakdown', ['result' => $result])->render();

    expect($html)->toContain('Metric breakdown chart', '-123.456', '321.123', 'custom.refund', 'Not shown')
        ->and($html)->toContain('width: 100%');

    $result['truncated'] = true;
    expect(view('filament-signals::partials.explorer-breakdown', ['result' => $result])->render())->not->toContain('Metric breakdown chart');

    $result = ['truncated' => false, 'rows' => [['dimensions' => [], 'value' => '12']]];
    expect(view('filament-signals::partials.explorer-breakdown', ['result' => $result])->render())->not->toContain('Metric breakdown chart');
});
