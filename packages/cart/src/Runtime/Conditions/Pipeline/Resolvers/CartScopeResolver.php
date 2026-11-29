<?php

declare(strict_types=1);

namespace AIArmada\Cart\Runtime\Conditions\Pipeline\Resolvers;

use AIArmada\Cart\Collections\CartConditionCollection;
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
        $amount = $currentAmount;
        $shippingAmount = 0;
        $waivesShipping = false;

        foreach ($conditions->sortByOrder() as $condition) {
            if ($condition->waivesShipping()) {
                $waivesShipping = true;

                continue;
            }

            $nextAmount = $condition->apply($amount);

            if ($condition->getType() === 'shipping') {
                $shippingAmount = max(0, min($nextAmount, $shippingAmount + $nextAmount - $amount));
            }

            $amount = $nextAmount;
        }

        if ($waivesShipping) {
            $amount -= min($shippingAmount, $amount);
        }

        return $amount;
    }
}
