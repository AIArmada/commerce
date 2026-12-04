<?php

declare(strict_types=1);

use AIArmada\FilamentPromotions\FilamentPromotionsPlugin;

it('creates the promotions plugin with its registered identifier', function (): void {
    $plugin = FilamentPromotionsPlugin::make();

    expect($plugin)->toBeInstanceOf(FilamentPromotionsPlugin::class)
        ->and($plugin->getId())->toBe('filament-promotions');
});
