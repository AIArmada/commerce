<?php

declare(strict_types=1);

use AIArmada\FilamentPromotions\FilamentPromotionsPlugin;
use AIArmada\FilamentPromotions\Resources\PromotionResource;
use AIArmada\FilamentPromotions\Widgets\PromotionStatsWidget;
use Filament\Panel;

it('registers the promotions resource and statistics widget', function (): void {
    $plugin = FilamentPromotionsPlugin::make();

    $panel = Panel::make()->id('promotions-test');
    $plugin->register($panel);

    expect($plugin->getId())->toBe('filament-promotions')
        ->and($panel->getResources())->toContain(PromotionResource::class)
        ->and($panel->getWidgets())->toContain(PromotionStatsWidget::class);
});
