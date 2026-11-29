<?php

declare(strict_types=1);

namespace AIArmada\Cart\Runtime\Conditions\Pipeline\Resolvers;

use AIArmada\Cart\Conditions\ConditionSelector;
use AIArmada\Cart\Conditions\Enums\ConditionFilterOperator;
use AIArmada\Cart\Models\CartItem;
use Illuminate\Support\Arr;

final class ConditionSelectorMatcher
{
    public function matches(CartItem $item, ?ConditionSelector $selector, ?int $subtotal = null): bool
    {
        foreach ($selector?->filters() ?? [] as $filter) {
            $actual = $this->field($item, $filter->field, $subtotal);
            $expected = $filter->value;

            if (in_array($filter->field, ['id', 'sku'], true)) {
                $expected = is_array($expected)
                    ? array_map(self::normalizeIdentifier(...), $expected)
                    : self::normalizeIdentifier($expected);
            }

            $numeric = (is_int($actual) || is_float($actual)) && (is_int($expected) || is_float($expected));
            $strings = is_string($actual) && is_string($expected);
            $comparable = $numeric || $strings;
            $contains = is_array($actual)
                ? in_array($expected, $actual, true)
                : (is_string($actual) && is_string($expected) && str_contains($actual, $expected));

            $matches = match ($filter->operator) {
                ConditionFilterOperator::EQ => $actual === $expected,
                ConditionFilterOperator::NEQ => $actual !== $expected,
                ConditionFilterOperator::GT => $comparable && $actual > $expected,
                ConditionFilterOperator::GTE => $comparable && $actual >= $expected,
                ConditionFilterOperator::LT => $comparable && $actual < $expected,
                ConditionFilterOperator::LTE => $comparable && $actual <= $expected,
                ConditionFilterOperator::IN => is_array($expected) && in_array($actual, $expected, true),
                ConditionFilterOperator::NOT_IN => is_array($expected) && ! in_array($actual, $expected, true),
                ConditionFilterOperator::CONTAINS => $contains,
                ConditionFilterOperator::NOT_CONTAINS => ! $contains,
                ConditionFilterOperator::STARTS_WITH => is_string($actual) && is_string($expected) && str_starts_with($actual, $expected),
                ConditionFilterOperator::ENDS_WITH => is_string($actual) && is_string($expected) && str_ends_with($actual, $expected),
            };

            if (! $matches) {
                return false;
            }
        }

        return true;
    }

    private static function normalizeIdentifier(mixed $value): mixed
    {
        return is_int($value) || is_float($value) ? (string) $value : $value;
    }

    public function field(CartItem $item, string $field, ?int $subtotal = null): mixed
    {
        return match ($field) {
            'id' => $item->id,
            'name' => $item->name,
            'price' => $item->getRawPriceWithoutConditions(),
            'quantity' => $item->quantity,
            'subtotal' => $subtotal ?? $item->getRawSubtotal(),
            'sku' => $item->getLineItemSku(),
            'category' => $item->getLineItemCategory(),
            default => Arr::get($item->attributes->toArray(), str_starts_with($field, 'attributes.') ? mb_substr($field, 11) : $field),
        };
    }
}
