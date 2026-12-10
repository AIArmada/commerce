<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Support\AnalyticsComparison;

it('ranks observed additive changes by full dimension tuple without inventing missing counts', function (): void {
    $query = new AnalyticsQuery('2026-10-01', '2026-10-07', dimensions: ['source', 'medium']);
    $current = ['rows' => [
        ['dimensions' => ['source' => 'search', 'medium' => 'organic'], 'value' => '20'],
        ['dimensions' => ['source' => 'mail', 'medium' => null], 'value' => '7'],
    ], 'truncated' => false, 'currency' => null];
    $previous = ['rows' => [
        ['dimensions' => ['source' => 'search', 'medium' => 'organic'], 'value' => '8'],
        ['dimensions' => ['source' => 'referral', 'medium' => null], 'value' => '3'],
    ], 'truncated' => false, 'currency' => null];

    $summary = AnalyticsComparison::summarize($query, $current, $previous);

    expect($summary['delta'])->toBe(16)
        ->and(array_column($summary['drivers'], 'delta'))->toBe([12, 7, -3])
        ->and(AnalyticsComparison::summarize($query, [...$current, 'truncated' => true], $previous))->toBeNull()
        ->and(AnalyticsComparison::summarize(new AnalyticsQuery('2026-10-01', '2026-10-07', metric: 'visitors'), $current, $previous))->toBeNull();
});

it('preserves signed integer minor units and suppresses unknown or overflowing changes', function (): void {
    $query = new AnalyticsQuery('2026-10-01', '2026-10-07', propertyId: 'property', metric: 'sum', field: 'net_revenue_minor');
    $current = ['rows' => [['dimensions' => [], 'value' => '-100']], 'truncated' => false, 'currency' => 'MYR'];
    $previous = ['rows' => [['dimensions' => [], 'value' => '200']], 'truncated' => false, 'currency' => 'MYR'];

    expect(AnalyticsComparison::summarize($query, $current, $previous)['delta'])->toBe(-300)
        ->and(AnalyticsComparison::summarize($query, [...$current, 'currency' => null], $previous))->toBeNull()
        ->and(AnalyticsComparison::summarize($query, [...$current, 'rows' => [['dimensions' => [], 'value' => null]]], $previous))->toBeNull()
        ->and(AnalyticsComparison::summarize($query, [...$current, 'rows' => [['dimensions' => [], 'value' => (string) PHP_INT_MIN]]], $previous))->toBeNull();
});
