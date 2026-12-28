<?php

declare(strict_types=1);

namespace AIArmada\Cart\Traits;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Collections\CartCollection;
use AIArmada\Cart\Collections\CartConditionCollection;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\ConditionFilter;
use AIArmada\Cart\Conditions\ConditionSelector;
use AIArmada\Cart\Conditions\ConditionTarget;
use AIArmada\Cart\Conditions\Enums\ConditionApplication;
use AIArmada\Cart\Conditions\Enums\ConditionFilterOperator;
use AIArmada\Cart\Conditions\Enums\ConditionScope;
use AIArmada\Cart\Contracts\RulesFactoryInterface;
use AIArmada\Cart\Events\ItemConditionAdded;
use AIArmada\Cart\Events\ItemConditionRemoved;
use AIArmada\Cart\Exceptions\InvalidCartConditionException;
use AIArmada\Cart\Models\CartItem;
use Closure;
use Exception;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

trait ManagesDynamicConditions
{
    /**
     * Initialize the dynamic conditions collection if not already done.
     */
    protected CartConditionCollection $dynamicConditions;

    /**
     * Rules factory for reconstructing dynamic conditions from metadata.
     *
     * @var RulesFactoryInterface<Cart, CartItem>|null
     */
    protected ?RulesFactoryInterface $rulesFactory = null;

    /**
     * Flag indicating persisted dynamic conditions have already been restored
     * for the current cart instance and rules factory.
     */
    protected bool $dynamicConditionsRestored = false;

    /**
     * Optional handler invoked when a dynamic condition fails to evaluate or restore.
     *
     * @var (callable(string, ?CartCondition, ?Throwable, array<string, mixed>): void)|null
     */
    protected $dynamicConditionFailureHandler = null;

    /**
     * Flag indicating dynamic conditions need re-evaluation.
     *
     * This implements a dirty-flag pattern to debounce condition evaluation.
     * Instead of evaluating after every cart modification, we mark conditions
     * as dirty and evaluate only when totals are requested.
     */
    protected bool $dynamicConditionsDirty = false;

    private bool $evaluatingDynamicConditions = false;

    /**
     * Set rules factory for dynamic condition persistence.
     *
     * @param  RulesFactoryInterface<Cart, CartItem>  $factory  Factory to create rule closures
     */
    public function setRulesFactory(RulesFactoryInterface $factory): static
    {
        if ($this->rulesFactory !== $factory) {
            $this->dynamicConditionsRestored = false;
        }

        $this->rulesFactory = $factory;

        return $this;
    }

    /**
     * Get the current rules factory.
     *
     * @return RulesFactoryInterface<Cart, CartItem>|null
     */
    public function getRulesFactory(): ?RulesFactoryInterface
    {
        return $this->rulesFactory;
    }

    /**
     * Register a dynamic condition that will be automatically applied/removed based on its rules.
     *
     * Smart detection supports multiple input types:
     * - CartCondition with rules already set
     * - String factory key (creates rules via factory)
     * - Array of factory keys (combines multiple rule sets)
     * - Closure that returns rules (evaluated automatically)
     *
     * @param  CartCondition|array<string, mixed>  $condition  The dynamic condition or condition data
     * @param  array<string|callable(Cart, CartItem|null): bool>|string|Closure|null  $rules  Rules as array, factory key(s), or closure
     * @param  string|array<string>|null  $ruleFactoryKey  Optional explicit key(s) for persistence
     * @param  array<string, mixed>  $metadata  Additional metadata to persist alongside the condition
     *
     * @throws InvalidArgumentException When invalid parameters are provided
     */
    public function registerDynamicCondition(
        CartCondition | array $condition,
        array | string | Closure | null $rules = null,
        string | array | null $ruleFactoryKey = null,
        array $metadata = []
    ): static {
        if (is_array($condition)) {
            $condition = $this->createConditionFromArray($condition, $rules, $ruleFactoryKey, $metadata);
        }

        if (! $condition->isDynamic()) {
            throw new InvalidArgumentException('Only dynamic conditions (with rules) can be registered.');
        }

        $this->initializeDynamicConditions();
        $this->dynamicConditions->put($condition->getName(), $condition);

        if ($ruleFactoryKey !== null) {
            $this->persistDynamicConditionMetadata($condition, $ruleFactoryKey, $metadata);
        }

        $this->markDynamicConditionsDirty();

        return $this;
    }

    /**
     * Register a callback that will be invoked when dynamic condition evaluation fails.
     *
     * @param  callable(string, ?CartCondition, ?Throwable, array<string, mixed>): void  $handler
     */
    public function onDynamicConditionFailure(callable $handler): static
    {
        $this->dynamicConditionFailureHandler = $handler;

        return $this;
    }

    /**
     * Get all registered dynamic conditions.
     */
    public function getDynamicConditions(): CartConditionCollection
    {
        $this->initializeDynamicConditions();

        return $this->dynamicConditions;
    }

    /**
     * Remove a dynamic condition.
     *
     * @param  string  $name  Name of the dynamic condition to remove
     */
    public function removeDynamicCondition(string $name): static
    {
        $this->initializeDynamicConditions();
        $condition = $this->dynamicConditions->getCondition($name);
        $this->dynamicConditions->forget($name);

        try {
            if ($condition !== null && $condition->getTargetDefinition()->scope === ConditionScope::ITEMS) {
                $removedItems = $this->removeMatchingItemConditions(
                    fn (CartItem $item, CartCondition $applied): bool => $applied->getName() === $name
                        && $this->matchesDynamicCondition($condition, $applied),
                    static function (array $metadata) use ($name): array {
                        if (is_array($metadata['dynamic_conditions'] ?? null)) {
                            unset($metadata['dynamic_conditions'][$name]);
                        }

                        return $metadata;
                    },
                );
            } else {
                $this->removeDynamicConditionMetadata($name);
                $removedItems = [];
            }
        } catch (Throwable $exception) {
            if ($condition !== null) {
                $this->dynamicConditions->put($name, $condition);
            }

            throw $exception;
        }

        $this->invalidatePipelineCache();
        $this->dispatchItemConditionRemovals($removedItems);

        if ($condition !== null && $this->matchesDynamicCondition($condition, $this->getConditionsFromStorage()->getCondition($name))) {
            $this->removeCondition($name);
        }

        return $this;
    }

    /**
     * Evaluate all dynamic conditions and apply/remove them based on their rules.
     *
     * This method clears the dirty flag before evaluation to prevent
     * infinite recursion when evaluation triggers getItems() which
     * would otherwise re-trigger evaluation.
     */
    public function evaluateDynamicConditions(): void
    {
        if ($this->evaluatingDynamicConditions || $this->syncingConditionProviders) {
            return;
        }

        $this->evaluatingDynamicConditions = true;

        try {
            $this->applyDynamicConditions();
        } finally {
            $this->evaluatingDynamicConditions = false;
        }
    }

    private function applyDynamicConditions(): void
    {
        $this->dynamicConditionsDirty = false;

        $this->initializeDynamicConditions();

        foreach ($this->dynamicConditions as $condition) {
            $targetDefinition = $condition->getTargetDefinition();

            if ($targetDefinition->scope === ConditionScope::ITEMS) {
                if (in_array($targetDefinition->application, [ConditionApplication::AGGREGATE, ConditionApplication::PER_GROUP], true)) {
                    $this->evaluateGroupedDynamicCondition($condition);
                } else {
                    $this->evaluateItemScopedDynamicCondition($condition);
                }

                continue;
            }

            $this->evaluateCartScopedDynamicCondition($condition);
        }
    }

    /**
     * Mark dynamic conditions as needing re-evaluation.
     *
     * Call this instead of evaluateDynamicConditions() when making
     * cart modifications. The actual evaluation will be deferred until
     * totals are requested, avoiding N evaluations in loops.
     */
    public function markDynamicConditionsDirty(): void
    {
        $this->dynamicConditionsDirty = true;
        $this->invalidatePipelineCache();
    }

    /**
     * Evaluate dynamic conditions only if they are dirty.
     *
     * This should be called before calculating totals to ensure
     * conditions are up-to-date while avoiding unnecessary evaluations.
     */
    public function evaluateDynamicConditionsIfDirty(): void
    {
        if ($this->dynamicConditionsDirty) {
            $this->evaluateDynamicConditions();
        }
    }

    /**
     * Check if dynamic conditions need re-evaluation.
     */
    public function isDynamicConditionsDirty(): bool
    {
        return $this->dynamicConditionsDirty;
    }

    /**
     * Restore dynamic conditions from metadata storage.
     */
    public function restoreDynamicConditions(): static
    {
        if ($this->rulesFactory === null) {
            return $this;
        }

        if ($this->dynamicConditionsRestored) {
            return $this;
        }

        $metadata = $this->storage->getMetadata(
            $this->getIdentifier(),
            $this->instance(),
            'dynamic_conditions'
        );

        $this->dynamicConditionsRestored = true;

        $metadataCount = is_array($metadata) ? count($metadata) : 0;

        if ($metadataCount > 0) {
            Log::debug('Restoring dynamic conditions', [
                'count' => $metadataCount,
                'identifier' => $this->getIdentifier(),
            ]);
        }

        if (empty($metadata) || ! is_array($metadata)) {
            return $this;
        }

        foreach ($metadata as $name => $conditionData) {
            if (! isset($conditionData['rule_factory_key'])) {
                continue;
            }

            $ruleFactoryKey = $conditionData['rule_factory_key'];

            try {
                $rules = $this->restoreRulesFromFactoryKey($ruleFactoryKey, $conditionData);

                $targetPayload = $this->resolveDynamicConditionTarget($conditionData);

                $condition = new CartCondition(
                    name: $name,
                    type: $conditionData['type'] ?? 'unknown',
                    target: $targetPayload,
                    value: $conditionData['value'] ?? 0,
                    attributes: $conditionData['attributes'] ?? [],
                    order: $conditionData['order'] ?? 0,
                    rules: $rules,
                    maxDiscount: is_int($conditionData['max_discount'] ?? null) ? $conditionData['max_discount'] : null
                );

                $this->initializeDynamicConditions();
                $this->dynamicConditions->put($condition->getName(), $condition);
            } catch (Exception $e) {
                $this->handleDynamicConditionFailure('restore', null, $e, [
                    'name' => $name,
                    'rule_factory_key' => $ruleFactoryKey,
                ]);

                continue;
            }
        }

        $this->markDynamicConditionsDirty();

        return $this;
    }

    /**
     * Clear all dynamic conditions and their metadata.
     */
    public function clearDynamicConditions(): static
    {
        foreach ($this->getDynamicConditions()->keys() as $name) {
            $this->removeDynamicCondition((string) $name);
        }

        $this->storage->putMetadata(
            $this->getIdentifier(),
            $this->instance(),
            'dynamic_conditions',
            []
        );

        return $this;
    }

    /**
     * Get persisted dynamic condition metadata.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getDynamicConditionMetadata(): array
    {
        $metadata = $this->storage->getMetadata(
            $this->getIdentifier(),
            $this->instance(),
            'dynamic_conditions'
        );

        return is_array($metadata) ? $metadata : [];
    }

    /**
     * Evaluate a mixed array of factory keys and direct closures.
     *
     * @param  array<string|callable(Cart, CartItem|null): bool>  $rules  Mixed array of factory keys and closures
     * @param  string|array<string>|null  $ruleFactoryKey  Reference to store factory keys for persistence
     *
     * @param-out list<string>|null  $ruleFactoryKey
     *
     * @param  array<mixed>  $metadata  Additional metadata for rule evaluation
     * @return list<callable(Cart, CartItem|null): bool>
     */
    protected function evaluateMixedRules(array $rules, string | array | null &$ruleFactoryKey, array $metadata = []): array
    {
        if ($this->rulesFactory === null) {
            throw new InvalidArgumentException(
                'Cannot use factory keys without setting a RulesFactory. Call setRulesFactory() first.'
            );
        }

        $evaluatedRules = [];
        $factoryKeys = [];

        foreach ($rules as $rule) {
            if (is_string($rule)) {
                if (! $this->rulesFactory->canCreateRules($rule)) {
                    throw new InvalidArgumentException("Unknown factory key: {$rule}");
                }

                $factoryRules = $this->rulesFactory->createRules($rule, $metadata);
                $evaluatedRules = array_merge($evaluatedRules, $factoryRules);
                $factoryKeys[] = $rule;
            } elseif (is_callable($rule)) {
                $evaluatedRules[] = $rule;
            } else {
                throw new InvalidArgumentException('Mixed rules must be strings (factory keys) or callables');
            }
        }

        $ruleFactoryKey = ! empty($factoryKeys) ? $factoryKeys : null;

        return $evaluatedRules;
    }

    /**
     * Restore rules from factory key(s).
     *
     * @param  string|array<string>  $ruleFactoryKey  Single key or array of keys
     * @param  array<string, mixed>  $metadata  Condition metadata
     * @return list<callable(Cart, CartItem|null): bool>
     */
    protected function restoreRulesFromFactoryKey(string | array $ruleFactoryKey, array $metadata): array
    {
        $factory = $this->rulesFactory ?? throw new InvalidArgumentException('Cannot restore rules without a rules factory.');

        if (is_string($ruleFactoryKey)) {
            if (! $factory->canCreateRules($ruleFactoryKey)) {
                throw new InvalidArgumentException("Cannot restore: Unknown factory key '{$ruleFactoryKey}'");
            }

            return $factory->createRules($ruleFactoryKey, $metadata);
        }

        $combinedRules = [];
        foreach ($ruleFactoryKey as $key) {
            if (! $factory->canCreateRules($key)) {
                throw new InvalidArgumentException("Cannot restore: Unknown factory key '{$key}'");
            }

            $rules = $factory->createRules($key, $metadata);
            $combinedRules = array_merge($combinedRules, $rules);
        }

        return $combinedRules;
    }

    /**
     * Smart helper to create condition from array data with intelligent rule handling.
     *
     * @param  array<string, mixed>  $data  Condition data (requires `target_definition`)
     * @param  array<string|callable(Cart, CartItem|null): bool>|string|Closure|null  $rules  Rules in any format
     * @param  string|array<string>|null  $ruleFactoryKey  Optional factory key(s)
     *
     * @param-out string|array<string>|null  $ruleFactoryKey
     *
     * @param  array<mixed>  $metadata  Additional metadata for rule evaluation
     */
    protected function createConditionFromArray(
        array $data,
        array | string | Closure | null $rules,
        string | array | null &$ruleFactoryKey,
        array $metadata = []
    ): CartCondition {
        $evaluatedRules = $this->evaluateRules($rules, $ruleFactoryKey, $metadata);

        $target = isset($data['target_definition'])
            ? ConditionTarget::from($data['target_definition'])
            : (isset($data['target']) ? ConditionTarget::from($data['target']) : null);

        if ($target === null) {
            throw new InvalidArgumentException('Condition target_definition is required.');
        }

        return new CartCondition(
            name: $data['name'] ?? throw new InvalidArgumentException('Condition name is required'),
            type: $data['type'] ?? 'percentage',
            target: $target,
            value: $data['value'] ?? 0,
            attributes: $data['attributes'] ?? [],
            order: $data['order'] ?? 0,
            rules: $evaluatedRules,
            maxDiscount: is_int($data['max_discount'] ?? null) ? $data['max_discount'] : null
        );
    }

    /**
     * Evaluate rules intelligently based on input type (like Filament's evaluate()).
     *
     * @param  array<string|callable(Cart, CartItem|null): bool>|string|Closure|null  $rules  Rules in various formats
     * @param  string|array<string>|null  $ruleFactoryKey  Will be set if string/array key is provided
     *
     * @param-out string|array<string>|null  $ruleFactoryKey
     *
     * @param  array<mixed>  $metadata  Additional metadata for rule evaluation
     * @return list<callable(Cart, CartItem|null): bool> Evaluated rules
     */
    protected function evaluateRules(
        array | string | Closure | null $rules,
        string | array | null &$ruleFactoryKey,
        array $metadata = []
    ): array {
        $factoryMetadata = array_key_exists('context', $metadata)
            ? $metadata
            : ['context' => $metadata];
        if (is_array($rules)) {
            $factoryKeys = [];
            $directRules = [];

            foreach ($rules as $rule) {
                if (is_string($rule)) {
                    $factoryKeys[] = $rule;
                } elseif (is_callable($rule)) {
                    $directRules[] = $rule;
                } else {
                    throw new InvalidArgumentException('Mixed rules must be strings (factory keys) or callables');
                }
            }

            if ($factoryKeys === []) {
                return $directRules;
            }

            if ($directRules === []) {
                return $this->evaluateFactoryKeyArray($factoryKeys, $ruleFactoryKey, $factoryMetadata);
            }

            return $this->evaluateMixedRules($rules, $ruleFactoryKey, $factoryMetadata);
        }

        if (is_string($rules)) {
            return $this->evaluateFactoryKey($rules, $ruleFactoryKey, $factoryMetadata);
        }

        if ($rules instanceof Closure) {
            $result = $rules();

            if (is_array($result)) {
                $evaluated = [];

                foreach ($result as $rule) {
                    if (! is_callable($rule)) {
                        throw new InvalidArgumentException('A rules closure must return callable rules.');
                    }

                    $evaluated[] = static fn (Cart $cart, ?CartItem $item): bool => (bool) $rule($cart, $item);
                }

                return $evaluated;
            }

            return [static fn (Cart $cart, ?CartItem $item): bool => (bool) $rules($cart, $item)];
        }

        throw new InvalidArgumentException('Rules must be an array, string factory key, array of factory keys, or Closure');
    }

    /**
     * Evaluate a single factory key.
     *
     * @param  string  $factoryKey  The factory key
     * @param  string|array<string>|null  $ruleFactoryKey  Reference to store key for persistence
     *
     * @param-out string  $ruleFactoryKey
     *
     * @param  array<mixed>  $metadata  Additional metadata for rule evaluation
     * @return list<callable(Cart, CartItem|null): bool>
     */
    protected function evaluateFactoryKey(string $factoryKey, string | array | null &$ruleFactoryKey, array $metadata = []): array
    {
        if ($this->rulesFactory === null) {
            throw new InvalidArgumentException(
                'Cannot use factory key without setting a RulesFactory. Call setRulesFactory() first.'
            );
        }

        if (! $this->rulesFactory->canCreateRules($factoryKey)) {
            throw new InvalidArgumentException("Unknown factory key: {$factoryKey}");
        }

        $ruleFactoryKey = $factoryKey;

        return $this->rulesFactory->createRules($factoryKey, $metadata);
    }

    /**
     * Evaluate an array of factory keys and combine their rules.
     *
     * @param  array<string>  $factoryKeys  Array of factory keys
     * @param  string|array<string>|null  $ruleFactoryKey  Reference to store keys for persistence
     *
     * @param-out array<string>  $ruleFactoryKey
     *
     * @param  array<mixed>  $metadata  Additional metadata for rule evaluation
     * @return list<callable(Cart, CartItem|null): bool>
     */
    protected function evaluateFactoryKeyArray(array $factoryKeys, string | array | null &$ruleFactoryKey, array $metadata = []): array
    {
        if ($this->rulesFactory === null) {
            throw new InvalidArgumentException(
                'Cannot use factory keys without setting a RulesFactory. Call setRulesFactory() first.'
            );
        }

        $combinedRules = [];

        foreach ($factoryKeys as $key) {
            if (! $this->rulesFactory->canCreateRules($key)) {
                throw new InvalidArgumentException("Unknown factory key: {$key}");
            }

            $rules = $this->rulesFactory->createRules($key, $metadata);
            $combinedRules = array_merge($combinedRules, $rules);
        }

        $ruleFactoryKey = $factoryKeys;

        return $combinedRules;
    }

    /**
     * Initialize the dynamic conditions collection if not already initialized.
     */
    protected function initializeDynamicConditions(): void
    {
        if (! isset($this->dynamicConditions)) {
            $this->dynamicConditions = new CartConditionCollection;
        }
    }

    /**
     * Persist dynamic condition metadata for later restoration.
     *
     * @param  CartCondition  $condition  The condition to persist
     * @param  string|array<string>  $ruleFactoryKey  Key(s) for rule recreation
     * @param  array<string, mixed>  $context  Additional metadata context for factories
     */
    protected function persistDynamicConditionMetadata(CartCondition $condition, string | array $ruleFactoryKey, array $context = []): void
    {
        $entry = [
            'type' => $condition->getType(),
            'target_scope' => $condition->getTargetDefinition()->scope->value,
            'target_definition' => $condition->getTargetDefinition()->toArray(),
            'value' => $condition->getValue(),
            'max_discount' => $condition->getMaxDiscount(),
            'attributes' => $condition->getAttributes(),
            'order' => $condition->getOrder(),
            'rule_factory_key' => $ruleFactoryKey,
            'created_at' => time(),
            'context' => $context['context'] ?? $context,
        ];

        $this->storage->mutateMetadata(
            $this->getIdentifier(),
            $this->instance(),
            'dynamic_conditions',
            function (?array $metadata) use ($condition, $entry): array {
                $metadata ??= [];
                $metadata[$condition->getName()] = $entry;

                return $metadata;
            }
        );
    }

    /**
     * Invoke the registered failure handler, if any.
     *
     * @param  array<string, mixed>  $context
     */
    protected function handleDynamicConditionFailure(
        string $operation,
        ?CartCondition $condition,
        ?Throwable $exception = null,
        array $context = []
    ): void {
        if ($this->dynamicConditionFailureHandler === null) {
            return;
        }

        ($this->dynamicConditionFailureHandler)($operation, $condition, $exception, $context);
    }

    /**
     * Remove dynamic condition metadata from storage.
     *
     * @param  string  $name  Name of the condition to remove
     */
    protected function removeDynamicConditionMetadata(string $name): void
    {
        $this->storage->mutateMetadata(
            $this->getIdentifier(),
            $this->instance(),
            'dynamic_conditions',
            function (?array $metadata) use ($name): ?array {
                if (! is_array($metadata) || ! isset($metadata[$name])) {
                    return $metadata;
                }

                unset($metadata[$name]);

                return $metadata;
            }
        );
    }

    /**
     * Handle dynamic conditions targeting cart-level scopes.
     */
    private function evaluateCartScopedDynamicCondition(CartCondition $condition): void
    {
        try {
            $shouldApply = $condition->shouldApply($this);
        } catch (Throwable $exception) {
            $this->handleDynamicConditionFailure('evaluate', $condition, $exception, [
                'scope' => $condition->getTargetDefinition()->scope->value,
            ]);

            if ($this->matchesDynamicCondition($condition, $this->getConditionsFromStorage()->getCondition($condition->getName()))) {
                $this->removeCondition($condition->getName());
            }

            return;
        }

        if ($shouldApply) {
            if (! $this->getConditionsFromStorage()->has($condition->getName())) {
                $staticCondition = $condition->withoutRules();
                $this->addCondition($staticCondition);
            }

            return;
        }

        if ($this->matchesDynamicCondition($condition, $this->getConditionsFromStorage()->getCondition($condition->getName()))) {
            $this->removeCondition($condition->getName());
        }
    }

    /**
     * Handle dynamic conditions targeting item-level scopes.
     */
    private function evaluateGroupedDynamicCondition(CartCondition $condition): void
    {
        $target = $condition->getTargetDefinition();
        $eligibleIds = [];
        $removeExpected = [];

        foreach ($this->getItemsFromStorage() as $item) {
            try {
                if ($condition->shouldApply($this, $item)) {
                    $eligibleIds[] = $item->id;
                }
            } catch (Throwable $exception) {
                $this->handleDynamicConditionFailure('evaluate', $condition, $exception, [
                    'scope' => ConditionScope::ITEMS->value,
                    'item_id' => $item->id,
                ]);
            }

            if ($this->matchesDynamicCondition($condition, $item->conditions->getCondition($condition->getName()))) {
                $removeExpected[$item->id][$condition->getName()] = $condition->getAttribute('condition_id');
            }
        }

        if ($removeExpected !== []) {
            $this->removeItemConditions($removeExpected);
        }

        $applied = $this->getConditionsFromStorage()->getCondition($condition->getName());

        if ($eligibleIds === []) {
            if ($this->matchesDynamicCondition($condition, $applied)) {
                $this->removeCondition($condition->getName());
            }

            return;
        }

        sort($eligibleIds, SORT_STRING);
        $selector = new ConditionSelector($target->selector?->filters() ?? [], $target->selector?->grouping);
        $selector->addFilter(new ConditionFilter('id', ConditionFilterOperator::IN, $eligibleIds));
        $restrictedTarget = new ConditionTarget($target->scope, $target->phase, $target->application, $selector, $target->meta);
        $static = $condition->withoutRules()->with(['target_definition' => $restrictedTarget]);

        if ($applied === null || ($this->matchesDynamicCondition($condition, $applied) && $applied->toArray() !== $static->toArray())) {
            $this->addCondition($static);
        }
    }

    /**
     * Handle dynamic conditions applied directly to individual lines.
     */
    private function evaluateItemScopedDynamicCondition(CartCondition $condition): void
    {
        $conditionName = $condition->getName();
        $appliedCond = $this->getConditionsFromStorage()->getCondition($conditionName);

        if ($this->matchesDynamicCondition($condition, $appliedCond)) {
            $this->removeCondition($conditionName);
        }

        $addedIds = [];
        $removeExpected = [];

        foreach ($this->getItemsFromStorage() as $item) {
            try {
                $shouldApply = $condition->shouldApply($this, $item);
            } catch (Throwable $exception) {
                $this->handleDynamicConditionFailure('evaluate', $condition, $exception, [
                    'scope' => ConditionScope::ITEMS->value,
                    'item_id' => $item->id,
                ]);
                if ($this->matchesDynamicCondition($condition, $item->conditions->getCondition($conditionName))) {
                    $removeExpected[$item->id][$conditionName] = $condition->getAttribute('condition_id');
                }

                continue;
            }

            if ($shouldApply) {
                if (! $item->conditions->has($conditionName)) {
                    $addedIds[] = $item->id;
                }

                continue;
            }

            if ($this->matchesDynamicCondition($condition, $item->conditions->getCondition($conditionName))) {
                $removeExpected[$item->id][$conditionName] = $condition->getAttribute('condition_id');
            }
        }

        $this->applyDynamicItemChanges($addedIds, $removeExpected, $condition->withoutRules());
    }

    /**
     * @param  list<string>  $addedIds
     * @param  array<string, array<string, string|null>>  $removeExpected
     */
    private function applyDynamicItemChanges(array $addedIds, array $removeExpected, CartCondition $condition): void
    {
        if ($addedIds === [] && $removeExpected === []) {
            return;
        }

        $addedSet = array_fill_keys($addedIds, true);
        $removed = [];
        $added = [];

        $mutated = $this->mutateItems(function (CartCollection $items) use ($addedSet, $removeExpected, $condition, &$removed, &$added): ?CartCollection {
            $changed = false;
            $conditionName = $condition->getName();

            foreach ($items as $item) {
                $updated = $item;
                $expected = $removeExpected[$item->id] ?? [];

                foreach ($item->conditions as $itemCondition) {
                    $name = $itemCondition->getName();

                    if (array_key_exists($name, $expected)
                        && $expected[$name] === $itemCondition->getAttribute('condition_id')) {
                        $removed[] = [$item->id, $itemCondition];
                        $updated = $updated->removeCondition($name);
                        $changed = true;
                    }
                }

                if (isset($addedSet[$item->id]) && ! $updated->conditions->has($conditionName)) {
                    $baseValue = $updated->getRawSubtotal();
                    $updated = $updated->addCondition($condition);
                    $added[] = [$item->id, $baseValue];
                    $changed = true;
                }

                if ($updated !== $item) {
                    $items->put($item->id, $updated);
                }
            }

            return $changed ? $items : null;
        }, evaluateDynamicConditions: false);

        if ($mutated === null) {
            return;
        }

        $this->conditionStorageChanged();

        foreach ($removed as $index => [$itemId, $itemCondition]) {
            $this->dispatchEvent(new ItemConditionRemoved($itemCondition, $this, $itemId, syncSnapshot: $index === 0 && $added === []));
        }

        foreach ($added as [$itemId, $baseValue]) {
            $this->dispatchEvent(new ItemConditionAdded($condition, $this, $itemId, $baseValue));
        }
    }

    private function matchesDynamicCondition(CartCondition $definition, ?CartCondition $applied): bool
    {
        return $applied !== null
            && $applied->getAttribute('condition_id') === $definition->getAttribute('condition_id')
            && $applied->getAttribute('is_global') === $definition->getAttribute('is_global');
    }

    /**
     * @param  array<string, mixed>  $conditionData
     * @return ConditionTarget|string|array<string, mixed>
     */
    private function resolveDynamicConditionTarget(array $conditionData): ConditionTarget | string | array
    {
        if (isset($conditionData['target_definition']) && is_array($conditionData['target_definition'])) {
            return ConditionTarget::from($conditionData['target_definition']);
        }

        throw new InvalidCartConditionException('Dynamic condition metadata missing target definition.');
    }
}
