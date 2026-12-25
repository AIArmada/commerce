<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Ingestion\Api\HeatmapQuery;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapType;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use Illuminate\Support\Str;

it('normalizes paths and validates bounded ranges and pagination', function (): void {
    $id = (string) Str::uuid();
    $query = new HeatmapQuery('2026-01-01', '2026-01-30', $id, '/partners', 'home-v1', HeatmapViewport::Desktop, HeatmapType::Scroll, null, 2, 50);

    expect($query->path)->toBe('/partners')
        ->and($query->viewport)->toBe(HeatmapViewport::Desktop)
        ->and($query->type)->toBe(HeatmapType::Scroll)
        ->and($query->elementPage)->toBe(2)
        ->and($query->elementLimit)->toBe(50)
        ->and((new HeatmapQuery('2026-01-01', '2026-01-30', $id, '/catalog/*', 'home-v1', HeatmapViewport::Mobile))->path)->toBe('/catalog/*');

    foreach ([
        ['2026-01-01', '2026-04-30', '/', 'v1', 1, 25],
        ['2026-02-01', '2026-01-01', '/', 'v1', 1, 25],
        ['2026-01-01', '2026-01-02', 'relative', 'v1', 1, 25],
        ['2026-01-01', '2026-01-02', '/a/../b', 'v1', 1, 25],
        ['2026-01-01', '2026-01-02', '/a%2Fb', 'v1', 1, 25],
        ['2026-01-01', '2026-01-02', '/?q=1', 'v1', 1, 25],
        ['2026-01-01', '2026-01-02', '/', 'bad version', 1, 25],
        ['2026-01-01', '2026-01-02', '/', 'v1', 0, 25],
        ['2026-01-01', '2026-01-02', '/', 'v1', 1, 101],
    ] as [$from, $until, $path, $version, $page, $limit]) {
        expect(fn () => new HeatmapQuery($from, $until, $id, $path, $version, HeatmapViewport::Desktop, HeatmapType::Click, null, $page, $limit))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(fn () => new HeatmapQuery('2026-01-01', '2026-01-02', 'not-a-uuid', '/', 'v1', HeatmapViewport::Desktop))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new HeatmapQuery('2026-01-01', '2026-01-02', $id, '/', 'v1', HeatmapViewport::Desktop, HeatmapType::Click, 'not-a-uuid'))
        ->toThrow(InvalidArgumentException::class);
});
