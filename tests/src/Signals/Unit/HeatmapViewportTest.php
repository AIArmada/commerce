<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;

it('maps viewport widths to canonical buckets', function (): void {
    expect(HeatmapViewport::fromWidth(1))->toBe(HeatmapViewport::Mobile)
        ->and(HeatmapViewport::fromWidth(390))->toBe(HeatmapViewport::Mobile)
        ->and(HeatmapViewport::fromWidth(599))->toBe(HeatmapViewport::Mobile)
        ->and(HeatmapViewport::fromWidth(600))->toBe(HeatmapViewport::Tablet)
        ->and(HeatmapViewport::fromWidth(820))->toBe(HeatmapViewport::Tablet)
        ->and(HeatmapViewport::fromWidth(1023))->toBe(HeatmapViewport::Tablet)
        ->and(HeatmapViewport::fromWidth(1024))->toBe(HeatmapViewport::Desktop)
        ->and(HeatmapViewport::fromWidth(1440))->toBe(HeatmapViewport::Desktop)
        ->and(HeatmapViewport::fromWidth(1599))->toBe(HeatmapViewport::Desktop)
        ->and(HeatmapViewport::fromWidth(1600))->toBe(HeatmapViewport::Wide)
        ->and(HeatmapViewport::fromWidth(8192))->toBe(HeatmapViewport::Wide);

    expect(HeatmapViewport::Mobile->canonicalWidth())->toBe(390)
        ->and(HeatmapViewport::Mobile->canonicalHeight())->toBe(844)
        ->and(HeatmapViewport::Tablet->canonicalWidth())->toBe(820)
        ->and(HeatmapViewport::Tablet->canonicalHeight())->toBe(1180)
        ->and(HeatmapViewport::Desktop->canonicalWidth())->toBe(1440)
        ->and(HeatmapViewport::Desktop->canonicalHeight())->toBe(900)
        ->and(HeatmapViewport::Wide->canonicalWidth())->toBe(1920)
        ->and(HeatmapViewport::Wide->canonicalHeight())->toBe(1080);
});

it('rejects unsupported viewport widths', function (int $width): void {
    expect(fn () => HeatmapViewport::fromWidth($width))->toThrow(InvalidArgumentException::class);
})->with([0, -1, 8193]);
