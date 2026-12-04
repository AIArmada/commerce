<?php

declare(strict_types=1);

use AIArmada\Vouchers\Compound\Enums\ItemSelectionStrategy;
use AIArmada\Vouchers\Compound\Enums\ProductMatcherType;

it('preserves the item selection strategy values and display metadata', function (): void {
    expect(ItemSelectionStrategy::cases())->toHaveCount(5);

    foreach ([
        [ItemSelectionStrategy::Cheapest, 'cheapest', 'Cheapest Item', 'Select the cheapest matching items for the discount'],
        [ItemSelectionStrategy::MostExpensive, 'most_expensive', 'Most Expensive Item', 'Select the most expensive matching items for the discount'],
        [ItemSelectionStrategy::First, 'first', 'First Added', 'Select items in the order they were added to cart'],
        [ItemSelectionStrategy::Last, 'last', 'Last Added', 'Select the most recently added items first'],
        [ItemSelectionStrategy::Random, 'random', 'Random', 'Select items randomly'],
    ] as [$strategy, $value, $label, $description]) {
        expect($strategy->value)->toBe($value)
            ->and($strategy->label())->toBe($label)
            ->and($strategy->description())->toBe($description);
    }
});

it('preserves product matcher values, display metadata and composite semantics', function (): void {
    expect(ProductMatcherType::cases())->toHaveCount(6);

    foreach ([
        [ProductMatcherType::Sku, 'sku', 'SKU Match', 'Match products by SKU/product ID', false],
        [ProductMatcherType::Category, 'category', 'Category Match', 'Match products by category', false],
        [ProductMatcherType::Price, 'price', 'Price Range', 'Match products within a price range', false],
        [ProductMatcherType::Attribute, 'attribute', 'Attribute Match', 'Match products by custom attribute', false],
        [ProductMatcherType::All, 'all', 'Match All (AND)', 'All conditions must match', true],
        [ProductMatcherType::Any, 'any', 'Match Any (OR)', 'Any condition can match', true],
    ] as [$type, $value, $label, $description, $composite]) {
        expect($type->value)->toBe($value)
            ->and($type->label())->toBe($label)
            ->and($type->description())->toBe($description)
            ->and($type->isComposite())->toBe($composite);
    }
});
