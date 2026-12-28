<?php

declare(strict_types=1);

namespace AIArmada\Cart\Runtime\Conditions\Pipeline\Resolvers;

use AIArmada\Cart\Collections\CartConditionCollection;
use AIArmada\Cart\Conditions\Enums\ConditionPhase;
use AIArmada\Cart\Conditions\Enums\ConditionScope;
use AIArmada\Cart\Runtime\Conditions\Pipeline\ConditionPipelinePhaseContext;

final class CartScopeResolver implements ConditionScopeResolverInterface
{
    public function supports(ConditionScope $scope): bool
    {
        return $scope === ConditionScope::CART;
    }

    public function resolve(
        ConditionPipelinePhaseContext $phaseContext,
        ConditionScope $scope,
        CartConditionCollection $conditions,
        int $currentAmount
    ): int {
        if ($phaseContext->phase === ConditionPhase::SHIPPING) {
            $shipping = $this->shippingTotal($phaseContext, $conditions, $currentAmount);
            $phaseContext->pipelineContext->state()->setShippingTotal($shipping);

            return $currentAmount + $shipping;
        }

        $taxExempt = $phaseContext->phase === ConditionPhase::TAX
            && $conditions->byType('tax_exemption')->isNotEmpty();

        foreach ($conditions->sortByOrder() as $condition) {
            if ($taxExempt && in_array($condition->getType(), ['tax', 'tax_exemption'], true)) {
                continue;
            }

            $nextAmount = $condition->apply($currentAmount);
            $phaseContext->pipelineContext->state()->record($condition, $nextAmount - $currentAmount);
            $currentAmount = $nextAmount;
        }

        return $currentAmount;
    }

    private function shippingTotal(ConditionPipelinePhaseContext $context, CartConditionCollection $conditions, int $merchandise): int
    {
        $shipping = 0;
        $ordered = $conditions->sortByOrder();

        $state = $context->pipelineContext->state();

        foreach ($ordered as $condition) {
            if (! $condition->waivesShipping() && $condition->isCharge()) {
                $delta = $condition->apply($merchandise) - $merchandise;
                $shipping += $delta;
                $state->record($condition, $delta, shippingBucket: true);
            }
        }

        foreach ($ordered as $condition) {
            if ($condition->waivesShipping()) {
                $state->record($condition, -$shipping, shippingBucket: true);

                return 0;
            }
        }

        foreach ($ordered as $condition) {
            if (! $condition->isCharge()) {
                $nextShipping = $condition->apply($shipping);
                $state->record($condition, $nextShipping - $shipping, shippingBucket: true);
                $shipping = $nextShipping;
            }
        }

        return $shipping;
    }
}
