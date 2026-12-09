<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Targeting\Evaluators;

use AIArmada\CommerceSupport\Targeting\Contracts\TargetingContextInterface;
use AIArmada\CommerceSupport\Targeting\Contracts\TargetingRuleEvaluator;

final readonly class CouponUsageLimitEvaluator implements TargetingRuleEvaluator
{
    public function supports(string $type): bool
    {
        return $type === $this->getType();
    }

    public function getType(): string
    {
        return 'coupon_usage_limit';
    }

    public function evaluate(array $rule, TargetingContextInterface $context): bool
    {
        $couponCode = $rule['code'] ?? $this->getCurrentCouponCode($context);

        if ($couponCode === null) {
            return true;
        }

        $maxUses = (int) ($rule['max_uses'] ?? 1);
        $currentUsage = $this->getUsageCount($couponCode, $context);

        return $currentUsage < $maxUses;
    }

    /**
     * @return array<string>
     */
    public function validate(array $rule): array
    {
        if (! isset($rule['max_uses'])) {
            return ["Rule must have 'max_uses' key"];
        }

        if (! is_numeric($rule['max_uses'])) {
            return ["'max_uses' must be numeric"];
        }

        return [];
    }

    private function getCurrentCouponCode(TargetingContextInterface $context): ?string
    {
        if (method_exists($context, 'getCouponCode')) {
            return $context->getCouponCode();
        }

        $couponCode = $context->getMetadata('coupon_code');

        if ($couponCode !== null) {
            return $couponCode;
        }

        if (method_exists($context, 'getCartMetadata')) {
            return $context->getCartMetadata('coupon_code');
        }

        return null;
    }

    private function getUsageCount(string $couponCode, TargetingContextInterface $context): int
    {
        if (method_exists($context, 'getCouponUsageCount')) {
            return $context->getCouponUsageCount($couponCode);
        }

        $usageKey = "coupon_usage_{$couponCode}";

        $usage = $context->getMetadata($usageKey);
        if ($usage !== null) {
            return (int) $usage;
        }

        $usage = $context->getUserAttribute($usageKey);
        if ($usage !== null) {
            return (int) $usage;
        }

        return 0;
    }
}
