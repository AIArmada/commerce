<?php

declare(strict_types=1);

namespace AIArmada\Cart\Runtime\Conditions\Pipeline\Resolvers;

use AIArmada\Cart\Collections\CartConditionCollection;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\ConditionGrouping;
use AIArmada\Cart\Conditions\Enums\ConditionApplication;
use AIArmada\Cart\Conditions\Enums\ConditionScope;
use AIArmada\Cart\Conditions\ItemConditionApplication;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Cart\Runtime\Conditions\Pipeline\ConditionPipelinePhaseContext;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

final class ItemsScopeResolver implements ConditionScopeResolverInterface
{
    public function __construct(
        private readonly ConditionSelectorMatcher $matcher = new ConditionSelectorMatcher,
    ) {}

    public function supports(ConditionScope $scope): bool
    {
        return $scope === ConditionScope::ITEMS;
    }

    public function resolve(
        ConditionPipelinePhaseContext $phaseContext,
        ConditionScope $scope,
        CartConditionCollection $conditions,
        int $currentAmount
    ): int {
        $state = $phaseContext->pipelineContext->state();
        $items = $state->items();
        $totals = $state->itemTotals();

        foreach ($conditions->sortByOrder() as $condition) {
            $target = $condition->getTargetDefinition();
            $matching = array_filter($items, fn (CartItem $item): bool => $this->matcher->matches($item, $target->selector, $totals[$item->id]));

            if ($matching === []) {
                continue;
            }

            $before = $this->sumTotals($totals);

            switch ($target->application) {
                case ConditionApplication::PER_ITEM:
                case ConditionApplication::PER_UNIT:
                    foreach ($matching as $id => $item) {
                        $totals[$id] = $target->application === ConditionApplication::PER_UNIT
                            ? ItemConditionApplication::perUnit($condition, $totals[$id], $item->quantity)
                            : $condition->apply($totals[$id]);
                    }

                    break;
                case ConditionApplication::PER_GROUP:
                    foreach ($this->groups($matching, $target->selector?->grouping) as $group) {
                        $this->applyGroup($condition, $group, $totals);
                    }

                    break;
                case ConditionApplication::AGGREGATE:
                    $this->applyGroup($condition, array_keys($matching), $totals);

                    break;
                case ConditionApplication::FREE_SHIPPING:
                    break;
            }

            $after = $this->sumTotals($totals);
            $next = $this->calculateNextAmount($currentAmount, $after, $before);

            if (! is_int($next)) {
                $next = BigInteger::of($currentAmount)->plus($after)->minus($before)->toInt();
            }

            $nextAmount = max(0, $next);
            $state->record($condition, $nextAmount - $currentAmount);
            $currentAmount = $nextAmount;
        }

        $state->setItemTotals($totals);

        return $currentAmount;
    }

    private function calculateNextAmount(int $currentAmount, int $after, int $before): int|float
    {
        return $currentAmount + $after - $before;
    }

    /**
     * @param  array<int|string, CartItem>  $items
     * @return list<list<int|string>>
     */
    private function groups(array $items, ?ConditionGrouping $grouping): array
    {
        $field = $grouping->groupBy ?? $grouping?->preset;
        $groups = [];
        $weights = [];

        foreach ($items as $id => $item) {
            $value = $field === null ? null : $this->matcher->field($item, $field);
            $key = is_scalar($value) ? serialize($value) : 'null';
            $groups[$key][] = $id;

            $weight = $grouping?->weightField === null ? 0 : $this->matcher->field($item, $grouping->weightField);
            $weights[$key] = ($weights[$key] ?? 0) + (is_int($weight) || is_float($weight) ? $weight : 0);
        }

        ksort($groups, SORT_STRING);

        if ($grouping?->weightField !== null) {
            uksort($groups, static fn (string $a, string $b): int => ($weights[$b] <=> $weights[$a]) ?: strcmp($a, $b));
        }

        $limit = $grouping?->limit;

        return array_values($limit !== null && $limit > 0 ? array_slice($groups, 0, $limit) : $groups);
    }

    /** @param array<int|string, int> $totals */
    private function sumTotals(array $totals): int
    {
        $exact = BigInteger::zero();

        foreach ($totals as $total) {
            $exact = $exact->plus($total);
        }

        return $exact->toInt();
    }

    /**
     * @param  list<int|string>  $ids
     * @param  array<int|string, int>  $totals
     */
    private function applyGroup(CartCondition $condition, array $ids, array &$totals): void
    {
        $before = $this->sumTotals(array_intersect_key($totals, array_flip($ids)));
        $after = $condition->apply($before);

        if ($before === $after) {
            return;
        }

        if ($before === 0) {
            $share = intdiv($after, count($ids));
            $remainder = $after % count($ids);

            foreach ($ids as $index => $id) {
                $totals[$id] = $share + ($index < $remainder ? 1 : 0);
            }

            return;
        }

        $remaining = $after;
        $remainders = [];

        foreach ($ids as $id) {
            $product = BigInteger::of($totals[$id])->multipliedBy($after);
            $share = $product->dividedBy($before, RoundingMode::Down)->toInt();
            $remainders[$id] = $product->remainder($before)->toInt();
            $totals[$id] = $share;
            $remaining -= $share;
        }

        arsort($remainders, SORT_NUMERIC);

        foreach (array_keys($remainders) as $id) {
            if ($remaining === 0) {
                break;
            }

            $totals[$id]++;
            $remaining--;
        }
    }
}
