<?php

declare(strict_types=1);

use AIArmada\FilamentChip\FilamentChipPlugin;
use AIArmada\FilamentChip\Pages\AnalyticsDashboardPage;
use AIArmada\FilamentChip\Resources\BankAccountResource;
use AIArmada\FilamentChip\Resources\ClientResource;
use AIArmada\FilamentChip\Resources\CompanyStatementResource;
use AIArmada\FilamentChip\Resources\PaymentResource;
use AIArmada\FilamentChip\Resources\PurchaseResource;
use AIArmada\FilamentChip\Resources\SendInstructionResource;
use AIArmada\FilamentChip\Widgets\ChipStatsWidget;
use Filament\Panel;

it('registers pages, resources, and widgets on the panel', function (): void {
    $plugin = FilamentChipPlugin::make();
    expect(app(FilamentChipPlugin::class))->toBe($plugin);

    $panel = Panel::make();

    $plugin->register($panel);

    expect($plugin->getId())->toBe('filament-chip');

    expect($panel->getPages())
        ->toContain(AnalyticsDashboardPage::class);

    expect($panel->getResources())
        ->toContain(PurchaseResource::class);

    expect($panel->getWidgets())
        ->toContain(ChipStatsWidget::class);
});

it('registers only real resources', function (): void {
    $plugin = FilamentChipPlugin::make()->developerResources();
    $panel = Panel::make();

    $plugin->register($panel);

    expect($panel->getResources())->toBe([
        PurchaseResource::class,
        ClientResource::class,
        PaymentResource::class,
        SendInstructionResource::class,
        BankAccountResource::class,
        CompanyStatementResource::class,
    ]);
});
