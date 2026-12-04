<?php

declare(strict_types=1);

use AIArmada\FilamentCart\Pages\CartDashboard;

it('uses configured navigation group for cart dashboard', function (): void {
    config(['filament-cart.navigation.group' => 'Operations']);

    expect(CartDashboard::getNavigationGroup())->toBe('Operations');
});
