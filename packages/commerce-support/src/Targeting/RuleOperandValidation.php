<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Targeting;

use AIArmada\CommerceSupport\Support\MoneyNormalizer;
use AIArmada\CommerceSupport\Targeting\Enums\TargetingRuleType;
use Brick\Math\Exception\MathException;
use InvalidArgumentException;

final class RuleOperandValidation
{
    /**
     * @param  array<string, mixed>  $rule
     * @return list<string>
     */
    public static function errors(TargetingRuleType $type, array $rule): array
    {
        $operator = $rule['operator'] ?? null;
        $numeric = in_array($type, [TargetingRuleType::CartValue, TargetingRuleType::CartQuantity, TargetingRuleType::CustomerLifetimeValue, TargetingRuleType::ProductQuantity, TargetingRuleType::ItemConstraint], true);

        if ($numeric) {
            try {
                if ($operator === 'between') {
                    $min = MoneyNormalizer::checkedMinor($rule['min'] ?? null);
                    $max = MoneyNormalizer::checkedMinor($rule['max'] ?? null);

                    if ($min > $max) {
                        return ['Minimum exceeds maximum'];
                    }
                } else {
                    MoneyNormalizer::checkedMinor($rule['value'] ?? null);
                }
            } catch (InvalidArgumentException | MathException) {
                return ['Numeric operands must be representable integers'];
            }
        }

        if ($type === TargetingRuleType::FirstPurchase && array_key_exists('value', $rule) && ! is_bool($rule['value'])) {
            return ['First purchase requires a boolean'];
        }

        if ($type === TargetingRuleType::CouponUsageLimit) {
            try {
                if (MoneyNormalizer::checkedMinor($rule['max_uses'] ?? null) < 0) {
                    return ['Usage limit cannot be negative'];
                }
            } catch (InvalidArgumentException | MathException) {
                return ['Invalid usage limit'];
            }
        }

        if (in_array($type, [TargetingRuleType::ItemAttribute, TargetingRuleType::ItemConstraint], true) && ! in_array($rule['match'] ?? 'any', ['any', 'all', 'none'], true)) {
            return ['Invalid item match mode'];
        }

        if ($type === TargetingRuleType::ItemConstraint && ! in_array($rule['constraint'] ?? 'quantity', ['quantity', 'price', 'total'], true)) {
            return ['Invalid item constraint'];
        }

        foreach (['attribute', 'key'] as $key) {
            if (array_key_exists($key, $rule) && (! is_string($rule[$key]) || mb_trim($rule[$key]) === '')) {
                return ['Invalid attribute or metadata key'];
            }
        }

        if (in_array($type, [TargetingRuleType::UserAttribute, TargetingRuleType::ItemAttribute], true) && in_array($operator, ['contains', 'starts_with', 'ends_with'], true) && ! is_string($rule['value'] ?? null)) {
            return ['String operand required'];
        }

        $identifiers = match ($type) {
            TargetingRuleType::UserSegment, TargetingRuleType::CategoryInCart, TargetingRuleType::ProductInCart => [$rule['values'] ?? $rule['value'] ?? null],
            TargetingRuleType::ProductQuantity => [$rule['products'] ?? $rule['product'] ?? null],
            TargetingRuleType::Geographic => [$rule['values'] ?? $rule['countries'] ?? null],
            TargetingRuleType::Channel, TargetingRuleType::Device, TargetingRuleType::Currency, TargetingRuleType::Referrer => [in_array($operator, ['in', 'not_in'], true) ? ($rule['values'] ?? null) : ($rule['value'] ?? null)],
            TargetingRuleType::PaymentMethod => array_intersect_key($rule, array_flip(['methods', 'exclude'])),
            TargetingRuleType::ReferralSource => array_intersect_key($rule, array_flip(['utm_source', 'utm_medium', 'utm_campaign', 'referrer_domain', 'sources', 'exclude_sources'])),
            default => [],
        };

        foreach ($identifiers as $identifier) {
            $values = is_array($identifier) ? $identifier : [$identifier];

            if ($values === []) {
                return ['Identifier list cannot be empty'];
            }

            foreach ($values as $value) {
                if ((! is_string($value) && ! is_int($value)) || mb_trim((string) $value) === '') {
                    return ['Invalid targeting identifier'];
                }
            }
        }

        foreach (['values', 'countries', 'products', 'methods', 'exclude', 'sources', 'exclude_sources'] as $key) {
            if (! array_key_exists($key, $rule) || ! is_array($rule[$key])) {
                continue;
            }

            if ($rule[$key] === []) {
                return ['Operand list cannot be empty'];
            }

            foreach ($rule[$key] as $value) {
                if (! is_scalar($value) || (is_string($value) && mb_trim($value) === '')) {
                    return ['Invalid operand list member'];
                }
            }
        }

        return [];
    }
}
