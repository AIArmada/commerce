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
            return $currentAmount + $this->shippingTotal($conditions, $currentAmount);
        }

        foreach ($conditions->sortByOrder() as $condition) {
            $currentAmount = $condition->apply($currentAmount);
        }

        return $currentAmount;
    }

    private function shippingTotal(CartConditionCollection $conditions, int $merchandise): int
    {
        $shipping = 0;
        $ordered = $conditions->sortByOrder();

        foreach ($ordered as $condition) {
            if ($condition->waivesShipping()) {
                return 0;
            }

            if ($condition->isCharge()) {
                $shipping += $condition->apply($merchandise) - $merchandise;
            }
        }

        foreach ($ordered as $condition) {
            if (! $condition->isCharge()) {
                $shipping = $condition->apply($shipping);
            }
        }

        return $shipping;
    }
}
