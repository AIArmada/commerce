<?php

declare(strict_types=1);

use AIArmada\FilamentInventory\FilamentInventoryPlugin;
use AIArmada\FilamentInventory\Resources\InventoryAllocationResource;
use AIArmada\FilamentInventory\Resources\InventoryBatchResource;
use AIArmada\FilamentInventory\Resources\InventoryLevelResource;
use AIArmada\FilamentInventory\Resources\InventoryLocationResource;
use AIArmada\FilamentInventory\Resources\InventoryMovementResource;
use AIArmada\FilamentInventory\Resources\InventorySerialResource;
use AIArmada\FilamentInventory\Widgets\InventoryStatsWidget;
use AIArmada\FilamentInventory\Widgets\LowInventoryAlertsWidget;
use Filament\Panel;

it('exposes a stable plugin id', function (): void {
    expect((new FilamentInventoryPlugin)->getId())->toBe('filament-inventory');
});

it('registers resources and widgets based on feature toggles', function (): void {
    config()->set('filament-inventory.features.batch_resource', false);
    config()->set('filament-inventory.features.serial_resource', false);
    config()->set('filament-inventory.features.expiring_batches_widget', false);
    config()->set('filament-inventory.features.reorder_suggestions_widget', false);
    config()->set('filament-inventory.features.backorders_widget', false);
    config()->set('filament-inventory.features.valuation_widget', false);
    config()->set('filament-inventory.features.kpi_widget', false);
    config()->set('filament-inventory.features.movement_trends_chart', false);
    config()->set('filament-inventory.features.abc_analysis_chart', false);

    $panel = Panel::make();

    (new FilamentInventoryPlugin)->register($panel);

    expect($panel->getResources())->toBe([
        InventoryLocationResource::class,
        InventoryLevelResource::class,
        InventoryMovementResource::class,
        InventoryAllocationResource::class,
    ]);
    expect(array_values($panel->getWidgets()))->toEqualCanonicalizing([
        InventoryStatsWidget::class,
        LowInventoryAlertsWidget::class,
    ]);
});

it('includes optional resources when toggles are enabled', function (): void {
    config()->set('filament-inventory.features.batch_resource', true);
    config()->set('filament-inventory.features.serial_resource', true);

    $panel = Panel::make();

    (new FilamentInventoryPlugin)->register($panel);

    expect($panel->getResources())->toContain(InventoryBatchResource::class, InventorySerialResource::class);
});
