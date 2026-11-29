<?php

declare(strict_types=1);

use AIArmada\Cart\Conditions\ConditionTarget;
use AIArmada\Cart\Conditions\Target;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Cart\Runtime\Conditions\Pipeline\Resolvers\ConditionSelectorMatcher;

it('matches selector operators strictly', function (string $field, string $operator, mixed $value, bool $expected): void {
    $item = new CartItem('sku-a', 'Example Product', 1000, 3, ['category' => 'books', 'tags' => ['sale', 'new']]);
    $target = Target::items()->where($field, $operator, $value)->build();

    expect(new ConditionSelectorMatcher)->matches($item, $target->selector)->toBe($expected);
})->with([
    ['quantity', '=', 3, true],
    ['quantity', '=', '3', false],
    ['quantity', '!=', 2, true],
    ['price', '>', 999, true],
    ['price', '>=', 1000, true],
    ['price', '<', 1001, true],
    ['price', '<=', 1000, true],
    ['category', 'in', ['books'], true],
    ['category', 'not-in', ['other'], true],
    ['name', '~', 'Product', true],
    ['attributes.tags', '~', 'sale', true],
    ['name', '!~', 'Missing', true],
    ['name', 'starts_with', 'Example', true],
    ['name', 'ends_with', 'Product', true],
    ['attributes.missing', '>', 0, false],
    ['attributes.missing', '=', null, true],
]);

it('requires every filter to match', function (): void {
    $item = new CartItem('a', 'A', 1000, 3, ['category' => 'books']);
    $target = Target::items()->where('quantity', '>=', 3)->whereAttribute('category', '=', 'other')->build();

    expect(new ConditionSelectorMatcher)->matches($item, $target->selector)->toBeFalse();
});

it('matches numeric DSL identifiers against string IDs and SKUs', function (): void {
    $item = new CartItem('123', 'Numeric SKU', 1000, 1, ['sku' => '1001']);
    $matcher = new ConditionSelectorMatcher;
    $id = ConditionTarget::from('items:id=123@item_discount/per-item');
    $sku = ConditionTarget::from('items:sku=1001@item_discount/per-item');

    expect($matcher->matches($item, $id->selector))->toBeTrue()
        ->and($matcher->matches($item, $sku->selector))->toBeTrue()
        ->and($matcher->matches($item, Target::items()->where('id', 'in', [123, 456])->build()->selector))->toBeTrue()
        ->and($matcher->matches($item, Target::items()->where('sku', 'not-in', [1001, 1002])->build()->selector))->toBeFalse();
});
