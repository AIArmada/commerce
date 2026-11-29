<?php

declare(strict_types=1);

namespace AIArmada\Cart\Runtime\Conditions\Pipeline\Resolvers;

use AIArmada\Cart\Collections\CartConditionCollection;
use AIArmada\Cart\Conditions\Enums\ConditionScope;
use AIArmada\Cart\Runtime\Conditions\Pipeline\ConditionPipelinePhaseContext;

final class DefaultScopeResolver implements ConditionScopeResolverInterface
{
    public function __construct(private readonly ConditionScope $scope) {}

    public function supports(ConditionScope $scope): bool
    {
        return $this->scope === $scope;
    }

    public function resolve(
        ConditionPipelinePhaseContext $phaseContext,
        ConditionScope $scope,
        CartConditionCollection $conditions,
        int $currentAmount
    ): int {
        foreach ($conditions->sortByOrder() as $condition) {
            $nextAmount = $condition->apply($currentAmount);
            $phaseContext->pipelineContext->state()->record($condition, $nextAmount - $currentAmount);
            $currentAmount = $nextAmount;
        }

        return $currentAmount;
    }
}
