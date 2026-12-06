<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\FilamentProducts\Queries\ProductStatsAggregator;
use AIArmada\FilamentProducts\Widgets\CategoryDistributionChart;
use AIArmada\FilamentProducts\Widgets\ProductTypeDistributionWidget;
use AIArmada\FilamentProducts\Widgets\TopSellingProductsWidget;
use AIArmada\Products\Queries\CatalogStatistics;

uses(FilamentTestCase::class);

beforeEach(function (): void {
    config()->set('products.owner.enabled', false);
});

it('resolves catalog statistics without an owner context when owner scoping is disabled', function (): void {
    expect(app(CatalogStatistics::class)->execute())->toBeArray()
        ->and(app(ProductStatsAggregator::class)->getStats())->toBeArray();
});

it('keeps dashboard widgets renderable without an owner context when owner scoping is disabled', function (string $widget): void {
    $instance = app($widget);
    $method = new ReflectionMethod($widget, 'withResolvedOwnerOrExplicitGlobal');

    expect($method->invoke($instance, static fn (): string => 'ok'))->toBe('ok');
})->with([
    CategoryDistributionChart::class,
    ProductTypeDistributionWidget::class,
    TopSellingProductsWidget::class,
]);
