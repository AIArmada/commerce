<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Ingestion\Support\HeatmapObservation;

function heatmapGeometryPoint(array $overrides = []): array
{
    return array_replace([
        'page_version' => 'home-v1',
        'viewport_bucket' => 'desktop',
        'viewport_width' => 1200,
        'viewport_height' => 800,
        'document_width' => 1200,
        'document_height' => 3000,
        'scroll_x' => 0,
        'scroll_y' => 600,
        'x_bp' => 2500,
        'y_bp' => 2667,
        'view_id' => '01920000-0000-4000-8000-000000000001',
        'rage' => false,
        'dead' => false,
    ], $overrides);
}

it('accepts consistent point geometry and normalizes optional flags', function (): void {
    $properties = HeatmapObservation::pointProperties(heatmapGeometryPoint([
        'element_key' => 'hero-explore',
        'element_x_bp' => 5000,
        'element_y_bp' => 2500,
        'rage' => true,
    ]));

    expect($properties['viewport_bucket'])->toBe('desktop')
        ->and($properties['view_id'])->toBe('01920000-0000-4000-8000-000000000001')
        ->and($properties['rage'])->toBeTrue()
        ->and($properties['dead'])->toBeFalse()
        ->and($properties['element_key'])->toBe('hero-explore');
});

it('rejects impossible or inconsistent point geometry', function (array $overrides): void {
    expect(fn () => HeatmapObservation::pointProperties(heatmapGeometryPoint($overrides)))->toThrow(InvalidArgumentException::class);
})->with([
    [['viewport_bucket' => 'mobile']],
    [['viewport_width' => 1024, 'viewport_bucket' => 'desktop', 'x_bp' => 9000]],
    [['scroll_y' => 3000]],
    [['scroll_y' => 0, 'y_bp' => 5000]],
    [['x_bp' => 10001]],
    [['y_bp' => -1]],
    [['page_version' => 'bad version']],
    [['view_id' => '01920000-0000-7000-8000-000000000001']],
    [['element_key' => 'hero-explore']],
    [['element_x_bp' => 5000]],
    [['element_key' => '../hero', 'element_x_bp' => 1, 'element_y_bp' => 1]],
    [['rage' => 'yes']],
]);

it('validates scroll reach against geometry and deduplication fields', function (): void {
    $base = [
        'page_version' => 'home-v1',
        'viewport_bucket' => 'desktop',
        'viewport_width' => 1200,
        'viewport_height' => 800,
        'document_width' => 1200,
        'document_height' => 3000,
        'scroll_x' => 0,
        'scroll_y' => 600,
        'view_id' => '01920000-0000-4000-8000-000000000001',
        'reach_bp' => 4667,
    ];

    expect(HeatmapObservation::reachProperties($base)['reach_bp'])->toBe(4667)
        ->and(fn () => HeatmapObservation::reachProperties([...$base, 'reach_bp' => 5000]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => HeatmapObservation::reachProperties([...$base, 'x_bp' => 100]))->toThrow(InvalidArgumentException::class);
});

it('reserves the heatmap namespace and blocks spatial properties on other events', function (): void {
    expect(fn () => HeatmapObservation::assertEventName('custom.engagement.heatmap_click'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => HeatmapObservation::assertEventName('custom.engagement.heatmap.future'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => HeatmapObservation::assertNoSpatialPropertiesForOtherEvents('custom.other', ['page_version' => 'v1']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => HeatmapObservation::assertNoSpatialPropertiesForOtherEvents('custom.engagement.heatmap.point', ['page_version' => 'v1']))->not->toThrow(InvalidArgumentException::class);
});

it('allows basis-point rounding tolerance on very tall documents', function (): void {
    $properties = HeatmapObservation::pointProperties(heatmapGeometryPoint([
        'document_width' => 1200,
        'document_height' => 65535,
        'scroll_y' => 10003,
        'x_bp' => 0,
        'y_bp' => 1526,
    ]));

    expect($properties['y_bp'])->toBe(1526);
});
