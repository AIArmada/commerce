<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Targeting\Evaluators;

use AIArmada\CommerceSupport\Targeting\Contracts\TargetingContextInterface;
use AIArmada\CommerceSupport\Targeting\Contracts\TargetingRuleEvaluator;

final readonly class PaymentMethodEvaluator implements TargetingRuleEvaluator
{
    public function supports(string $type): bool
    {
        return $type === $this->getType();
    }

    public function getType(): string
    {
        return 'payment_method';
    }

    public function evaluate(array $rule, TargetingContextInterface $context): bool
    {
        $paymentMethod = $this->getPaymentMethod($context);

        if ($paymentMethod === null) {
            return ! isset($rule['methods']) && isset($rule['exclude']);
        }

        $paymentMethod = mb_strtolower($paymentMethod);

        if (isset($rule['exclude'])) {
            $excludeMethods = array_map('strtolower', (array) $rule['exclude']);
            if (in_array($paymentMethod, $excludeMethods, true)) {
                return false;
            }
        }

        if (isset($rule['methods'])) {
            $allowedMethods = array_map('strtolower', (array) $rule['methods']);

            return in_array($paymentMethod, $allowedMethods, true);
        }

        return true;
    }

    /**
     * @return array<string>
     */
    public function validate(array $rule): array
    {
        if (! isset($rule['methods']) && ! isset($rule['exclude'])) {
            return ["Rule must have 'methods' or 'exclude' key"];
        }

        return [];
    }

    private function getPaymentMethod(TargetingContextInterface $context): ?string
    {
        if (method_exists($context, 'getPaymentMethod')) {
            return $context->getPaymentMethod();
        }

        return $context->getMetadata('payment_method');
    }
}
