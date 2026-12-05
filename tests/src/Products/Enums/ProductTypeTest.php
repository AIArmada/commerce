<?php

declare(strict_types=1);

use AIArmada\Products\Enums\ProductType;

it('preserves product type values, icons and fulfillment defaults', function (): void {
    expect(ProductType::cases())->toHaveCount(6);

    foreach ([
        [ProductType::Simple, 'simple', 'heroicon-o-cube', false, true, true, false],
        [ProductType::Configurable, 'configurable', 'heroicon-o-squares-2x2', true, true, true, false],
        [ProductType::Composite, 'composite', 'heroicon-o-cube-transparent', false, false, false, true],
        [ProductType::Digital, 'digital', 'heroicon-o-cloud-arrow-down', false, false, false, false],
        [ProductType::Service, 'service', 'heroicon-o-wrench-screwdriver', false, false, false, false],
        [ProductType::Subscription, 'subscription', 'heroicon-o-arrow-path', false, true, false, false],
    ] as [$type, $value, $icon, $variants, $inventory, $physical, $composite]) {
        expect($type->value)->toBe($value)
            ->and($type->label())->not->toBeEmpty()
            ->and($type->icon())->toBe($icon)
            ->and($type->supportsVariantsByDefault())->toBe($variants)
            ->and($type->hasVariants())->toBe($variants)
            ->and($type->tracksInventoryByDefault())->toBe($inventory)
            ->and($type->requiresShippingByDefault())->toBe($physical)
            ->and($type->isPhysical())->toBe($physical)
            ->and($type->isComposite())->toBe($composite);
    }

    expect(ProductType::tryFrom('bundle'))->toBeNull();
});
