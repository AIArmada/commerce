<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\Conditions\Actions;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\ConditionTarget;
use AIArmada\Cart\Conditions\Enums\ConditionScope;
use AIArmada\Cart\Contracts\RulesFactoryInterface;
use AIArmada\Cart\Exceptions\InvalidCartConditionException;
use AIArmada\Cart\Features\Conditions\Models\Condition;
use AIArmada\Cart\Features\Snapshots\Api\SnapshotConditionLookup;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Cart\Runtime\CartInstanceManager;
use AIArmada\Cart\Support\CartLimits;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

final class ApplyStoredCondition
{
    /** @param RulesFactoryInterface<Cart, CartItem> $rulesFactory */
    public function __construct(
        private readonly CartInstanceManager $cartInstanceManager,
        private readonly RulesFactoryInterface $rulesFactory,
        private readonly SnapshotConditionLookup $snapshots,
    ) {}

    /**
     * @throws Exception
     */
    public function apply(string $snapshotId, string $conditionId, ?string $customName = null): CartCondition
    {
        $cart = $this->snapshots->requireOwnedSnapshot($snapshotId);
        $conditionModel = $this->findStoredCondition($conditionId, forItems: false);
        $condition = $conditionModel->createCondition($customName);

        $cartInstance = $this->cartInstanceManager->resolveForSnapshot($cart);

        if ($conditionModel->isDynamic()) {
            $factoryKeys = $conditionModel->getRuleFactoryKeys();

            $cartInstance->registerDynamicCondition(
                $condition,
                ruleFactoryKey: count($factoryKeys) === 1 ? $factoryKeys[0] : $factoryKeys,
                metadata: ['context' => $conditionModel->getRuleContext()],
            );

            return $condition;
        }

        $cartInstance->addCondition($condition);

        return $condition;
    }

    /**
     * @throws Exception
     */
    public function applyToItem(
        string $snapshotId,
        string $itemId,
        string $conditionId,
        ?string $customName = null,
    ): CartCondition {
        $cart = $this->snapshots->requireOwnedSnapshot($snapshotId);
        $conditionModel = $this->findStoredCondition($conditionId, forItems: true);

        if ($conditionModel->isDynamic()) {
            throw new Exception('Dynamic item-level conditions cannot be applied to a single item.');
        }

        $condition = $conditionModel->createCondition($customName);

        $cartInstance = $this->cartInstanceManager->resolveForSnapshot($cart);
        if (! $cartInstance->addItemCondition($itemId, $condition)) {
            throw new Exception('Item not found in cart');
        }

        return $condition;
    }

    /**
     * Apply an ad-hoc custom condition to a cart.
     *
     * Required keys in $data: name, type, target (condition-target DSL), value.
     * Optional keys: order (int), attributes (array), is_dynamic (bool),
     * dynamic_rules (factory_keys allowlist + context).
     *
     * Authorization contract: this action validates shape and value syntax but
     * does NOT decide who may grant discounts or charges. Every caller must
     * authorize first — the Filament caller enforces this through its resource
     * policies and constrained form schema before invoking this action.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws Exception
     */
    public function applyCustom(string $snapshotId, array $data): CartCondition
    {
        $cart = $this->snapshots->requireOwnedSnapshot($snapshotId);
        $validated = $this->validateCustomData($data);
        $cartInstance = $this->cartInstanceManager->resolveForSnapshot($cart);

        $rulesDefinition = Condition::normalizeRulesDefinition(
            $data['dynamic_rules'] ?? null,
            ! empty($data['is_dynamic']),
        );

        $rules = null;
        if ($rulesDefinition !== null) {
            $rules = [];

            foreach ($rulesDefinition['factory_keys'] as $factoryKey) {
                if (! $this->rulesFactory->canCreateRules($factoryKey)) {
                    throw new Exception("Unsupported rule factory key [{$factoryKey}]");
                }

                $rules = array_merge(
                    $rules,
                    $this->rulesFactory->createRules($factoryKey, ['context' => $rulesDefinition['context']]),
                );
            }
        }

        $attributes = array_merge(
            is_array($data['attributes'] ?? null) ? $data['attributes'] : [],
            ['source' => 'custom'],
        );

        try {
            $condition = new CartCondition(
                name: $validated['name'],
                type: $validated['type'],
                target: ConditionTarget::from($validated['target']),
                value: $validated['value'],
                attributes: $attributes,
                order: $validated['order'],
                rules: $rules,
            );
        } catch (InvalidCartConditionException | InvalidArgumentException $exception) {
            throw new Exception($exception->getMessage(), previous: $exception);
        }

        if ($rulesDefinition !== null) {
            $factoryKeys = $rulesDefinition['factory_keys'];

            $cartInstance->registerDynamicCondition(
                $condition,
                ruleFactoryKey: count($factoryKeys) === 1 ? $factoryKeys[0] : $factoryKeys,
                metadata: ['context' => $rulesDefinition['context']],
            );
        } else {
            $cartInstance->addCondition($condition);
        }

        return $condition;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, type: string, target: string, value: string|int|float, order: int}
     *
     * @throws Exception
     */
    private function validateCustomData(array $data): array
    {
        $limits = CartLimits::fromConfig();

        $name = $data['name'] ?? null;
        $type = $data['type'] ?? null;
        $target = $data['target'] ?? null;
        $value = $data['value'] ?? null;

        if (! is_string($name) || mb_trim($name) === '') {
            throw new Exception('Custom condition name is required.');
        }

        if (! is_string($type) || mb_trim($type) === '') {
            throw new Exception('Custom condition type is required.');
        }

        if (! is_string($target) || mb_trim($target) === '') {
            throw new Exception('Custom condition target is required.');
        }

        if (mb_strlen($name) > $limits->maxStringLength || mb_strlen($type) > $limits->maxStringLength) {
            throw new Exception("Custom condition name and type cannot exceed {$limits->maxStringLength} characters.");
        }

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw new Exception('Custom condition value must be a string, integer, or float.');
        }

        if (is_string($value) && mb_trim($value) === '') {
            throw new Exception('Custom condition value cannot be empty.');
        }

        $order = $data['order'] ?? 0;

        if (! is_int($order) && ! (is_string($order) && filter_var($order, FILTER_VALIDATE_INT) !== false)) {
            throw new Exception('Custom condition order must be an integer.');
        }

        $attributes = $data['attributes'] ?? [];

        if (! is_array($attributes)) {
            throw new Exception('Custom condition attributes must be an array.');
        }

        foreach (Condition::RESERVED_ATTRIBUTE_KEYS as $reserved) {
            if (array_key_exists($reserved, $attributes)) {
                throw new Exception("Custom condition attribute [{$reserved}] is reserved.");
            }
        }

        return [
            'name' => $name,
            'type' => $type,
            'target' => $target,
            'value' => $value,
            'order' => (int) $order,
        ];
    }

    /**
     * @throws Exception
     */
    private function findStoredCondition(string $conditionId, bool $forItems): Condition
    {
        if (! Condition::ownerScopingEnabled()) {
            $condition = $this->baseConditionQuery($forItems)->find($conditionId);

            if (! $condition instanceof Condition) {
                throw new Exception('Condition not found or access denied');
            }

            return $condition;
        }

        /** @var Condition $condition */
        $condition = OwnerWriteGuard::findOrFailForOwner(
            Condition::class,
            $conditionId,
            includeGlobal: OwnerScopeConfigFactory::fromConfig('cart.owner')->includeGlobal,
            message: 'Condition is not accessible in the current owner scope.',
        );

        if (! $condition->is_active) {
            throw new Exception('Condition is not active.');
        }

        if ($forItems && ConditionTarget::from((string) $condition->target)->scope !== ConditionScope::ITEMS) {
            throw new Exception('Condition is not an item-level condition.');
        }

        return $condition;
    }

    /**
     * @return Builder<Condition>
     */
    private function baseConditionQuery(bool $forItems): Builder
    {
        $query = Condition::query()->active();

        if ($forItems) {
            $query->forItems();
        }

        return $query;
    }
}
