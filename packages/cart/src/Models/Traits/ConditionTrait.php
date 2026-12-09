<?php

declare(strict_types=1);

namespace AIArmada\Cart\Models\Traits;

use AIArmada\Cart\Collections\CartConditionCollection;
use AIArmada\Cart\Conditions\CartCondition;
use Illuminate\Support\Collection;

trait ConditionTrait
{
    public function addCondition(CartCondition $condition): static
    {
        $conditions = $this->conditions->toArray();
        $conditions[$condition->getName()] = $condition;

        return new static(
            $this->id,
            $this->name,
            $this->price,
            $this->quantity,
            $this->attributes->toArray(),
            $conditions,
            $this->associatedModel
        );
    }

    public function removeCondition(string $name): static
    {
        $conditions = $this->conditions->toArray();
        unset($conditions[$name]);

        return new static(
            $this->id,
            $this->name,
            $this->price,
            $this->quantity,
            $this->attributes->toArray(),
            $conditions,
            $this->associatedModel
        );
    }

    public function clearConditions(): static
    {
        return new static(
            $this->id,
            $this->name,
            $this->price,
            $this->quantity,
            $this->attributes->toArray(),
            [],
            $this->associatedModel
        );
    }

    public function hasCondition(string $name): bool
    {
        return $this->conditions->has($name);
    }

    public function hasConditions(): bool
    {
        return $this->conditions->isNotEmpty();
    }

    public function getCondition(string $name): ?CartCondition
    {
        return $this->conditions->get($name);
    }

    public function getConditions(): CartConditionCollection
    {
        return $this->conditions;
    }

    /**
     * @param  array<string, CartCondition|array<string, mixed>>|Collection  $conditions
     */
    private function normalizeConditions(array | Collection $conditions): CartConditionCollection
    {
        if ($conditions instanceof CartConditionCollection) {
            return $conditions;
        }
        $collection = new CartConditionCollection;
        if (is_array($conditions)) {
            foreach ($conditions as $key => $condition) {
                if ($condition instanceof CartCondition) {
                    $collection->put($condition->getName(), $condition);
                } elseif (is_array($condition)) {
                    $collection->put($key, CartCondition::fromArray($condition));
                }
            }
        } elseif ($conditions instanceof Collection) {
            foreach ($conditions as $condition) {
                if ($condition instanceof CartCondition) {
                    $collection->put($condition->getName(), $condition);
                }
            }
        }

        return $collection;
    }
}
