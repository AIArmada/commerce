<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\Conditions\Models;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\ConditionTarget;
use AIArmada\Cart\Contracts\RulesFactoryInterface;
use AIArmada\Cart\Database\Factories\ConditionFactory;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Cart\Support\CartMoney;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Support\Str;
use InvalidArgumentException;
use OwenIt\Auditing\Contracts\Auditable;
use RuntimeException;

/**
 * Condition model for creating reusable condition configurations.
 *
 * This model stores conditions that can be used to quickly create cart
 * conditions with predefined settings.
 *
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $owner_scope
 * @property string $id
 * @property string $name
 * @property string|null $display_name
 * @property string|null $description
 * @property string $type
 * @property string $target
 * @property array<mixed>|null $target_definition
 * @property string $value
 * @property string|null $operator
 * @property bool $is_charge
 * @property bool $is_dynamic
 * @property bool $is_discount
 * @property bool $is_percentage
 * @property string|null $parsed_value
 * @property int $order
 * @property array<mixed>|null $attributes
 * @property array{factory_keys?: array<int, string>, context?: array<string, mixed>}|null $rules
 * @property bool $is_active
 * @property bool $is_global
 * @property CarbonImmutable|null $deactivated_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Condition extends Model implements Auditable
{
    public const array RESERVED_ATTRIBUTE_KEYS = [
        'condition_id',
        'condition_name',
        'is_global',
        'definition_hash',
        '__provider',
    ];

    use HasCommerceAudit;

    /** @use HasFactory<ConditionFactory> */
    use HasFactory;

    use HasOwner {
        scopeForOwner as baseScopeForOwner;
    }
    use HasOwnerScopeConfig;
    use HasOwnerScopeKey;
    use HasUuids;
    use LogsCommerceActivity;

    protected static function newFactory(): ConditionFactory
    {
        return ConditionFactory::new();
    }

    protected static string $ownerScopeConfigKey = 'cart.owner';

    /** @var list<string> */
    protected $hidden = [
        'owner_scope',
    ];

    /**
     * Indicates if the model should be timestamped.
     */
    public $timestamps = true;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'display_name',
        'description',
        'type',
        'target',
        'target_definition',
        'value',
        'operator',
        'is_charge',
        'is_dynamic',
        'is_discount',
        'is_percentage',
        'parsed_value',
        'order',
        'attributes',
        'rules',
        'is_active',
        'is_global',
        'deactivated_at',
    ];

    public function getAuditInclude(): array
    {
        return [
            'owner_type',
            'owner_id',
            'name',
            'display_name',
            'description',
            'type',
            'target',
            'target_definition',
            'value',
            'operator',
            'is_charge',
            'is_dynamic',
            'is_discount',
            'is_percentage',
            'parsed_value',
            'order',
            'attributes',
            'rules',
            'is_active',
            'is_global',
        ];
    }

    /**
     * @param  array{factory_keys?: mixed, context?: mixed}|null  $rules
     * @return array{factory_keys: array<int, string>, context: array<string, mixed>}|null
     */
    public static function normalizeRulesDefinition(?array $rules, bool $isDynamic): ?array
    {
        if (! $isDynamic || empty($rules)) {
            return null;
        }

        $factoryKeys = [];
        if (isset($rules['factory_keys']) && is_array($rules['factory_keys'])) {
            foreach ($rules['factory_keys'] as $key) {
                if (! is_string($key) || $key === '') {
                    continue;
                }

                $factoryKeys[] = $key;
            }
        }

        if ($factoryKeys === []) {
            return null;
        }

        $context = [];
        if (isset($rules['context']) && is_array($rules['context'])) {
            foreach ($rules['context'] as $key => $value) {
                if ($key === '') {
                    continue;
                }

                $normalizedValue = self::normalizeContextValue($value);

                if ($normalizedValue === null) {
                    continue;
                }

                $context[$key] = $normalizedValue;
            }
        }

        return [
            'factory_keys' => $factoryKeys,
            'context' => $context,
        ];
    }

    /**
     * Get the table associated with the model.
     */
    public function getTable(): string
    {
        return config('cart.database.conditions_table', 'conditions');
    }

    public static function ownerScopingEnabled(): bool
    {
        return OwnerScopeConfigFactory::fromConfig('cart.owner')->enabled;
    }

    public static function resolveCurrentOwner(): ?EloquentModel
    {
        if (! self::ownerScopingEnabled()) {
            return null;
        }

        /** @var EloquentModel|null $owner */
        $owner = OwnerContext::resolve();

        return $owner;
    }

    /**
     * Compute derived fields from the value.
     */
    public function computeDerivedFields(): void
    {
        $value = (string) $this->value;

        if (str_contains($value, '%')) {
            $this->operator = '%';
            $this->is_percentage = true;
            $this->parsed_value = (string) ((float) mb_rtrim($value, '%') / 100);
        } elseif (str_starts_with($value, '+')) {
            $this->operator = '+';
            $this->is_percentage = false;
            $this->parsed_value = mb_ltrim($value, '+');
        } elseif (str_starts_with($value, '-')) {
            $this->operator = '-';
            $this->is_percentage = false;
            $this->parsed_value = $value;
        } elseif (str_starts_with($value, '*')) {
            $this->operator = '*';
            $this->is_percentage = false;
            $this->parsed_value = mb_ltrim($value, '*');
        } elseif (str_starts_with($value, '/')) {
            $this->operator = '/';
            $this->is_percentage = false;
            $this->parsed_value = mb_ltrim($value, '/');
        } else {
            $this->operator = '+';
            $this->is_percentage = false;
            $this->parsed_value = $value;
        }

        $numericValue = (float) $this->parsed_value;
        if ($this->operator === '%') {
            $this->is_discount = $numericValue < 0;
            $this->is_charge = $numericValue > 0;
        } elseif ($this->operator === '*') {
            $this->is_discount = $numericValue < 1;
            $this->is_charge = $numericValue > 1;
        } elseif ($this->operator === '/') {
            $this->is_discount = $numericValue > 1;
            $this->is_charge = $numericValue > 0 && $numericValue < 1;
        } else {
            $this->is_discount = $this->operator === '-';
            $this->is_charge = $this->operator === '+';
        }

        $factoryKeys = $this->getRuleFactoryKeys();

        $this->is_dynamic = ! empty($factoryKeys);

        if (! $this->is_dynamic) {
            $this->rules = null;
        }
    }

    /**
     * Check if this condition is a discount type.
     */
    public function isDiscount(): bool
    {
        return $this->is_discount;
    }

    /**
     * Check if this condition is a charge/fee.
     */
    public function isCharge(): bool
    {
        return $this->is_charge;
    }

    /**
     * Check if the condition is a fee.
     */
    public function isFee(): bool
    {
        return in_array($this->type, ['fee', 'surcharge']);
    }

    protected function getActivityLogName(): string
    {
        return 'cart';
    }

    /**
     * Check if the condition is a tax.
     */
    public function isTax(): bool
    {
        return $this->type === 'tax';
    }

    /**
     * Check if the condition is for shipping.
     */
    public function isShipping(): bool
    {
        return $this->type === 'shipping';
    }

    /**
     * Check if value is a percentage.
     */
    public function isPercentage(): bool
    {
        return $this->is_percentage;
    }

    /**
     * Check if this is a dynamic condition.
     */
    public function isDynamic(): bool
    {
        return $this->is_dynamic;
    }

    /**
     * @return array<int, string>
     */
    public function getRuleFactoryKeys(): array
    {
        $rules = $this->rulesDefinition();

        if ($rules === null) {
            return [];
        }

        $keys = $rules['factory_keys'] ?? [];

        if (! is_array($keys)) {
            return [];
        }

        return array_values(array_filter($keys, static function ($key): bool {
            return $key !== '';
        }));
    }

    /**
     * @return array<string, mixed>
     */
    public function getRuleContext(): array
    {
        $rules = $this->rulesDefinition();

        if ($rules === null) {
            return [];
        }

        $context = $rules['context'] ?? [];

        return is_array($context) ? $context : [];
    }

    /**
     * Check if this condition is global (auto-applied).
     */
    public function isGlobal(): bool
    {
        return $this->is_global;
    }

    /**
     * Get formatted value for display.
     */
    public function getFormattedValueAttribute(): string
    {
        if ($this->isPercentage()) {
            return $this->value;
        }

        $rawValue = $this->value;
        $normalized = mb_ltrim($rawValue, '+');
        $formatted = CartMoney::formatMinor(
            $this->fixedValueToMinor($normalized),
            $this->resolveCurrency(),
        );

        return str_starts_with($rawValue, '+')
            ? '+' . $formatted
            : $formatted;
    }

    /**
     * Convert the condition's fixed-value syntax to minor units.
     *
     * Fixed-value syntax contract (no exceptions):
     * - Integer strings are already minor units: '+5' = 5 minor, '-250' = -250 minor.
     * - Decimal strings are major units with half-up rounding: '+5.00' = 500 minor.
     * - Percentage strings ('-10%', '+8%') are rates, not money.
     *
     * The '+5' (5 minor) versus '+5.00' (500 minor) cliff is intentional: whole
     * numbers are exact minor units to avoid float ambiguity. Authors who mean
     * major units must write the decimal form.
     */
    private function fixedValueToMinor(string $value): int
    {
        if (! str_contains($value, '.')) {
            return (int) $value;
        }

        return CartMoney::minorFromDecimal($value, $this->resolveCurrency());
    }

    /**
     * Convert condition to CartCondition data array.
     *
     * @return array<string, mixed>
     */
    public function toConditionArray(?string $customName = null): array
    {
        return $this->buildConditionArray(
            $customName,
            ConditionTarget::from($this->target),
        );
    }

    /**
     * Build the condition data from one normalized target value object.
     *
     * @return array<string, mixed>
     */
    private function buildConditionArray(?string $customName, ConditionTarget $target): array
    {
        $factoryKeys = $this->getRuleFactoryKeys();

        return [
            'name' => $customName ?? $this->display_name ?? $this->name,
            'type' => $this->type,
            'target' => $this->target,
            'target_definition' => $target->toArray(),
            'value' => $this->value,
            'order' => $this->order,
            'attributes' => array_merge($this->attributes ?? [], [
                'condition_id' => $this->id,
                'condition_name' => $this->name,
                'is_global' => $this->is_global,
            ]),
            'rules' => $this->is_dynamic ? [
                'factory_keys' => $factoryKeys,
                'context' => $this->getRuleContext(),
            ] : null,
            'is_global' => $this->is_global,
        ];
    }

    /**
     * Create a CartCondition instance from this condition.
     */
    public function createCondition(?string $customName = null): CartCondition
    {
        $target = ConditionTarget::from($this->target);
        $data = $this->buildConditionArray($customName, $target);

        $rules = $this->buildRuleCallables();

        return new CartCondition(
            name: $data['name'],
            type: $data['type'],
            target: $target,
            value: $data['value'],
            attributes: $data['attributes'],
            order: $data['order'],
            rules: $rules
        );
    }

    /**
     * Scope query to the specified owner.
     *
     * When null is explicitly passed inside an explicit global context, this
     * returns global-only records (owner_type IS NULL AND owner_id IS NULL).
     *
     * @param  Builder<static>  $query
     * @param  EloquentModel|string|null  $owner  The owner to scope to; omit to resolve current owner; pass null only in explicit global context
     * @param  bool  $includeGlobal  Whether to include global (ownerless) records
     * @return Builder<static>
     */
    public function scopeForOwner(Builder $query, EloquentModel | string | null $owner = OwnerContext::CURRENT, bool $includeGlobal = false): Builder
    {
        if (! OwnerScopeConfigFactory::fromConfig('cart.owner')->enabled) {
            return $query;
        }

        if ($owner === OwnerContext::CURRENT) {
            $owner = self::resolveCurrentOwner();

            OwnerContext::assertResolvedOrExplicitGlobal(
                $owner,
                self::class . ' requires an owner context or explicit global context.',
            );
        }

        if (is_string($owner)) {
            throw new InvalidArgumentException('Owner must be an Eloquent model, null, or omitted.');
        }

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            self::class . ' requires an owner context or explicit global context.',
        );

        /** @var Builder<static> $scoped */
        $scoped = $this->baseScopeForOwner($query, $owner, $includeGlobal);

        return $scoped;
    }

    /**
     * Boot the model and set up event listeners.
     */
    protected static function booted(): void
    {
        self::saving(function (Condition $condition): void {
            if ($condition->isDirty('is_active') && $condition->is_active === false && $condition->getOriginal('is_active') === true) {
                $condition->deactivated_at = CarbonImmutable::now();
            } elseif ($condition->isDirty('is_active') && $condition->is_active === true) {
                $condition->deactivated_at = null;
            }

            if (OwnerScopeConfigFactory::fromConfig('cart.owner')->enabled) {
                $ownerType = $condition->owner_type;
                $ownerId = $condition->owner_id;
                $currentOwner = self::resolveCurrentOwner();

                if (($ownerType === null) xor ($ownerId === null)) {
                    throw new InvalidArgumentException('Condition owner_type and owner_id must both be set or both be null.');
                }

                if ($ownerType !== null && $ownerId !== null) {
                    if ($currentOwner !== null) {
                        if (
                            $ownerType !== $currentOwner->getMorphClass()
                            || (string) $ownerId !== (string) $currentOwner->getKey()
                        ) {
                            throw new RuntimeException('Conditions cannot be saved with an owner that does not match the current owner context.');
                        }
                    } elseif (OwnerContext::isExplicitGlobal()) {
                        throw new RuntimeException('Conditions cannot be saved with an explicit owner inside an explicit global owner context.');
                    } else {
                        throw new RuntimeException('Conditions cannot be saved with an explicit owner when no owner context is active.');
                    }
                } elseif ($currentOwner !== null) {
                    if (OwnerScopeConfigFactory::fromConfig('cart.owner')->autoAssignOnCreate) {
                        $condition->assignOwner($currentOwner);
                    }
                } elseif (! OwnerContext::isExplicitGlobal()) {
                    throw new RuntimeException('Conditions require an owner context when cart.owner.enabled=true.');
                }
            }

            $condition->computeDerivedFields();
            $condition->target_definition = ConditionTarget::from($condition->target)->toArray();

            $rules = $condition->rules;

            $condition->rules = self::normalizeRulesDefinition(
                is_array($rules) ? $rules : null,
                $condition->is_dynamic,
            );
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order' => 'integer',
            'attributes' => 'array',
            'rules' => 'array',
            'target_definition' => 'array',
            'is_charge' => 'boolean',
            'is_dynamic' => 'boolean',
            'is_discount' => 'boolean',
            'is_percentage' => 'boolean',
            'is_active' => 'boolean',
            'is_global' => 'boolean',
            'deactivated_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Scope to filter active conditions.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Scope to filter by condition type.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function ofType(Builder $query, string $type): void
    {
        $query->where('type', $type);
    }

    /**
     * Scope to filter by condition target.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function forItems(Builder $query): void
    {
        $query->where(function (Builder $query): void {
            $query->where('target', 'like', 'items@%')
                ->orWhere('target', 'like', 'items:%');
        });
    }

    /**
     * Scope to filter discounts.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function discounts(Builder $query): void
    {
        $query->where('is_discount', true);
    }

    /**
     * Scope to filter charges/fees.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function charges(Builder $query): void
    {
        $query->where('is_charge', true);
    }

    /**
     * Scope to filter dynamic conditions.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function dynamic(Builder $query): void
    {
        $query->where('is_dynamic', true);
    }

    /**
     * Scope to filter global conditions.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function global(Builder $query): void
    {
        $query->where('is_global', true)
            ->where('is_active', true);
    }

    /**
     * Scope to filter percentage-based conditions.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function percentageBased(Builder $query): void
    {
        $query->where('is_percentage', true);
    }

    /**
     * @return list<callable(Cart, CartItem|null): bool>|null
     */
    protected function buildRuleCallables(): ?array
    {
        $factoryKeys = $this->getRuleFactoryKeys();

        if ($factoryKeys === []) {
            return null;
        }

        /** @var RulesFactoryInterface<Cart, CartItem> $rulesFactory */
        $rulesFactory = app(RulesFactoryInterface::class);
        $context = $this->getRuleContext();

        $rules = [];

        foreach ($factoryKeys as $factoryKey) {
            if (! $rulesFactory->canCreateRules($factoryKey)) {
                throw new InvalidArgumentException("Unsupported rule factory key [{$factoryKey}]");
            }

            $rules = array_merge(
                $rules,
                $rulesFactory->createRules($factoryKey, ['context' => $context])
            );
        }

        return $rules;
    }

    protected function resolveCurrency(): string
    {
        return CartMoney::currency();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function rulesDefinition(): ?array
    {
        $rules = $this->rules;

        return is_array($rules) ? $rules : null;
    }

    /**
     * Maximum nesting depth accepted in rule-context values.
     */
    private const MAX_CONTEXT_DEPTH = 32;

    /**
     * Normalize one rule-context value.
     *
     * Strings are trimmed and coerced: 'true'/'false' to booleans, JSON
     * documents to arrays, comma-separated lists to arrays, and numeric
     * strings to int/float. The comma-splitting is intentional (the admin UI
     * documents comma-separated lists for multi-value parameters), so values
     * that legitimately contain commas must be passed as arrays or JSON.
     */
    private static function normalizeContextValue(mixed $value, int $depth = 0): mixed
    {
        if ($depth > self::MAX_CONTEXT_DEPTH) {
            throw new InvalidArgumentException(
                'Condition rule context exceeds the maximum nesting depth of ' . self::MAX_CONTEXT_DEPTH . '.'
            );
        }

        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::normalizeContextValue($item, $depth + 1), $value);
        }

        if (is_bool($value) || (is_numeric($value) && ! is_string($value))) {
            return $value;
        }

        if (! is_string($value)) {
            return $value;
        }

        $trimmed = Str::of($value)->trim()->toString();

        if ($trimmed === '') {
            return null;
        }

        $lower = mb_strtolower($trimmed);
        if ($lower === 'true') {
            return true;
        }

        if ($lower === 'false') {
            return false;
        }

        if (str_starts_with($trimmed, '[') || str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }

        if (str_contains($trimmed, ',')) {
            return array_values(array_filter(
                array_map(static fn (string $segment): mixed => self::normalizeContextValue($segment, $depth + 1), explode(',', $trimmed)),
                static fn (mixed $segment): bool => ! (is_string($segment) && $segment === ''),
            ));
        }

        if (is_numeric($trimmed)) {
            if (str_contains($trimmed, '.') || str_contains($trimmed, 'e') || str_contains($trimmed, 'E')) {
                return (float) $trimmed;
            }

            return (int) $trimmed;
        }

        return $trimmed;
    }
}
