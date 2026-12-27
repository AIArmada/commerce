<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;
use AIArmada\FilamentSignals\Features\Reporting\Support\ExplorerFields;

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

it('keeps the results table when groups exceed the breakdown chart limit', function (): void {
    $result = ['truncated' => false, 'rows' => array_map(
        static fn (int $index): array => ['dimensions' => ['event_name' => "event-{$index}"], 'value' => $index],
        range(1, 21),
    )];

    expect(view('filament-signals::partials.explorer-breakdown', ['result' => $result])->render())
        ->toContain('event-20')
        ->not->toContain('event-21');
    expect(ExplorerFields::needsResultsTable($result))->toBeTrue();

    array_pop($result['rows']);
    expect(ExplorerFields::needsResultsTable($result))->toBeFalse();
});
