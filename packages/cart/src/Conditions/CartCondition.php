<?php

declare(strict_types=1);

namespace AIArmada\Cart\Conditions;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Conditions\Enums\ConditionApplication;
use AIArmada\Cart\Conditions\Enums\ConditionPhase;
use AIArmada\Cart\Conditions\Enums\ConditionScope;
use AIArmada\Cart\Exceptions\InvalidCartConditionException;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Cart\Support\CartMoney;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use JsonException;
use JsonSerializable;

final class CartCondition implements Arrayable, Jsonable, JsonSerializable
{
    private ConditionTarget $target;

    private ?PercentageRate $percentageRate = null;

    private string | int $value;

    /**
     * @var list<callable(Cart, CartItem|null): bool>|null
     */
    private ?array $rules = null;

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<callable(Cart, CartItem|null): bool>|null  $rules
     * @param  ConditionTarget|string|array<string, mixed>  $target
     */
    public function __construct(
        private string $name,
        private string $type,
        ConditionTarget | string | array $target,
        string | int | float $value,
        private array $attributes = [],
        private int $order = 0,
        ?array $rules = null,
        private ?self $staticConditionCache = null,
        private ?int $maxDiscount = null
    ) {
        $this->target = ConditionTarget::from($target);
        $this->value = $this->normalizeValue($value);
        $this->rules = $rules;
        $this->validateCondition();
    }

    public function __toString(): string
    {
        return sprintf(
            '%s (%s): %s',
            $this->name,
            $this->type,
            $this->value
        );
    }

    /**
     * Create condition from array
     *
     * @param  array<string, mixed>  $data
     *                                      Requires `target_definition` (structured array or value object).
     */
    public static function fromArray(array $data): static
    {
        $targetData = $data['target_definition'] ?? null;

        if ($targetData === null) {
            throw new InvalidCartConditionException('Condition target_definition is required.');
        }

        $target = ConditionTarget::from($targetData);
        $maxDiscount = self::normalizeMaxDiscount($data['max_discount'] ?? null);

        return new self(
            name: $data['name'] ?? throw new InvalidCartConditionException('Condition name is required'),
            type: $data['type'] ?? throw new InvalidCartConditionException('Condition type is required'),
            target: $target,
            value: $data['value'] ?? throw new InvalidCartConditionException('Condition value is required'),
            attributes: $data['attributes'] ?? [],
            order: $data['order'] ?? 0,
            rules: $data['rules'] ?? null,
            maxDiscount: $maxDiscount
        );
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getTargetDefinition(): ConditionTarget
    {
        return $this->target;
    }

    public function getValue(): string | int
    {
        return $this->value;
    }

    /**
     * Get condition attributes
     *
     * @return array<string, mixed>
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    public function getAttribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    public function hasAttribute(string $key): bool
    {
        return array_key_exists($key, $this->attributes);
    }

    public function getOrder(): int
    {
        return $this->order;
    }

    public function getMaxDiscount(): ?int
    {
        return $this->maxDiscount;
    }

    public function waivesShipping(): bool
    {
        return $this->target->application === ConditionApplication::FREE_SHIPPING;
    }

    /**
     * Apply condition to a value using integer arithmetic.
     *
     * @param  int  $amountCents  The amount in cents
     * @return int The result in cents
     */
    public function apply(int $amountCents): int
    {
        if ($this->waivesShipping()) {
            return $amountCents;
        }

        $roundingMode = $this->getRoundingMode();

        $result = match ($this->getOperator()) {
            '+' => $amountCents + $this->parseFixedValue(),
            '-' => $amountCents - $this->parseFixedValue(),
            '*' => $this->applyMultiplier($amountCents, $roundingMode),
            '/' => $this->applyDivision($amountCents, $roundingMode),
            '%' => $this->applyPercentage($amountCents, $roundingMode),
            default => $amountCents,
        };

        if ($this->maxDiscount !== null && $result < $amountCents) {
            $result = max($result, $amountCents - $this->maxDiscount);
        }

        return max(0, $result);
    }

    public function getCalculatedValue(int $baseValue): int
    {
        return $this->apply($baseValue) - $baseValue;
    }

    public function isDiscount(): bool
    {
        $operator = $this->getOperator();

        if ($operator === '-') {
            return true;
        }

        if ($operator === '%') {
            return $this->getPercentageRate()->isDiscount();
        }

        return false;
    }

    public function isCharge(): bool
    {
        $operator = $this->getOperator();

        if ($operator === '+') {
            return true;
        }

        if ($operator === '%') {
            return $this->getPercentageRate()->isCharge();
        }

        return false;
    }

    public function isPercentage(): bool
    {
        return $this->getOperator() === '%';
    }

    /**
     * Create a modified copy of the condition
     *
     * @param  array<string, mixed>  $changes
     */
    public function with(array $changes): static
    {
        $targetInput = $changes['target_definition']
            ?? $this->target;

        $maxDiscount = array_key_exists('max_discount', $changes)
            ? self::normalizeMaxDiscount($changes['max_discount'])
            : $this->maxDiscount;

        return new static(
            name: $changes['name'] ?? $this->name,
            type: $changes['type'] ?? $this->type,
            target: $targetInput,
            value: $changes['value'] ?? $this->value,
            attributes: $changes['attributes'] ?? $this->attributes,
            order: $changes['order'] ?? $this->order,
            rules: $changes['rules'] ?? $this->rules,
            maxDiscount: $maxDiscount
        );
    }

    public function isDynamic(): bool
    {
        return $this->rules !== null && ! empty($this->rules);
    }

    /**
     * Get the rules for this condition
     *
     * @return list<callable(Cart, CartItem|null): bool>|null
     */
    public function getRules(): ?array
    {
        return $this->rules;
    }

    public function shouldApply(Cart $cart, ?CartItem $item = null): bool
    {
        if (! $this->isDynamic()) {
            return true;
        }

        if ($this->rules === null) {
            return true;
        }

        foreach ($this->rules as $rule) {
            if (! $rule($cart, $item)) {
                return false;
            }
        }

        return true;
    }

    public function withoutRules(): static
    {
        if (! $this->isDynamic()) {
            return new static(
                name: $this->name,
                type: $this->type,
                target: $this->target,
                value: $this->value,
                attributes: $this->attributes,
                order: $this->order,
                rules: null,
                maxDiscount: $this->maxDiscount
            );
        }

        if ($this->staticConditionCache instanceof self) {
            return $this->staticConditionCache;
        }

        $this->staticConditionCache = new static(
            name: $this->name,
            type: $this->type,
            target: $this->target,
            value: $this->value,
            attributes: $this->attributes,
            order: $this->order,
            rules: null,
            maxDiscount: $this->maxDiscount
        );

        return $this->staticConditionCache;
    }

    public function getPercentageRate(): PercentageRate
    {
        if ($this->percentageRate === null) {
            if (! $this->isPercentage()) {
                throw new InvalidCartConditionException('Cannot get percentage rate for non-percentage condition');
            }
            $this->percentageRate = PercentageRate::fromPercentString((string) $this->value);
        }

        return $this->percentageRate;
    }

    /**
     * Convert to array
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type,
            'target_definition' => $this->target->toArray(),
            'value' => $this->value,
            'max_discount' => $this->maxDiscount,
            'attributes' => $this->attributes,
            'order' => $this->order,
            'rules' => $this->rules,
            'operator' => $this->getOperator(),
            'parsed_value' => $this->isPercentage() ? $this->getPercentageRate()->basisPoints : $this->parseFixedValue(),
            'is_discount' => $this->isDiscount(),
            'is_charge' => $this->isCharge(),
            'is_percentage' => $this->isPercentage(),
            'is_dynamic' => $this->isDynamic(),
        ];
    }

    /**
     * Convert to JSON
     *
     * @param  int  $options  JSON encode options
     */
    public function toJson($options = 0): string
    {
        $json = json_encode($this->jsonSerialize(), $options);

        if ($json === false) {
            throw new JsonException('Failed to encode condition to JSON');
        }

        return $json;
    }

    /**
     * JSON serialize
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private function normalizeValue(string | int | float $value): string | int
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_float($value)) {
            return CartMoney::minorFromDecimal((string) $value);
        }

        return $value;
    }

    private static function normalizeMaxDiscount(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (! is_int($value)) {
            throw new InvalidCartConditionException('Condition max_discount must be an integer in minor units');
        }

        return $value;
    }

    private function validateCondition(): void
    {
        if (empty(mb_trim($this->name))) {
            throw new InvalidCartConditionException('Condition name cannot be empty');
        }

        if (empty(mb_trim($this->type))) {
            throw new InvalidCartConditionException('Condition type cannot be empty');
        }

        if ($this->value === '') {
            throw new InvalidCartConditionException('Condition value cannot be empty');
        }

        if ($this->maxDiscount !== null && $this->maxDiscount < 0) {
            throw new InvalidCartConditionException('Condition max_discount cannot be negative');
        }

        if ($this->waivesShipping()
            && ($this->target->scope !== ConditionScope::CART || $this->target->phase !== ConditionPhase::SHIPPING)) {
            throw new InvalidCartConditionException('Free shipping conditions must target the cart at the shipping phase');
        }

        if ($this->isPercentage()) {
            $this->getPercentageRate();
        } else {
            $this->parseFixedValue();
        }
    }

    private function getOperator(): string
    {
        $value = (string) $this->value;

        if (str_ends_with($value, '%') || str_starts_with($value, '%')) {
            return '%';
        }

        return match ($value[0] ?? '') {
            '+' => '+',
            '-' => '-',
            '*' => '*',
            '/' => '/',
            default => '+',
        };
    }

    private function parseFixedValue(): int
    {
        $value = (string) $this->value;

        if (in_array($value[0] ?? '', ['+', '-', '*', '/'])) {
            $numericPart = mb_substr($value, 1);
        } else {
            $numericPart = $value;
        }

        if (! is_numeric($numericPart)) {
            throw new InvalidCartConditionException("Invalid condition value: {$this->value}");
        }

        if (in_array(mb_strtoupper(mb_trim($value)), ['INF', '-INF', 'INFINITY', '-INFINITY', 'NAN'], true)) {
            throw new InvalidCartConditionException("Invalid condition value: {$this->value}");
        }

        $floatValue = (float) $numericPart;
        if (! is_finite($floatValue)) {
            throw new InvalidCartConditionException("Invalid condition value: {$this->value}");
        }

        if (str_contains($numericPart, '.')) {
            return CartMoney::minorFromDecimal($numericPart);
        }

        return (int) $numericPart;
    }

    private function parseMultiplier(): float
    {
        $value = (string) $this->value;

        if (in_array($value[0] ?? '', ['*', '/'])) {
            $numericPart = mb_substr($value, 1);
        } else {
            $numericPart = $value;
        }

        if (! is_numeric($numericPart)) {
            throw new InvalidCartConditionException("Invalid multiplier value: {$this->value}");
        }

        return abs((float) $numericPart);
    }

    private function getRoundingMode(): string
    {
        if (function_exists('config')) {
            return config('cart.money.rounding_mode', 'half_up');
        }

        return 'half_up';
    }

    private function applyPercentage(int $amountCents, string $roundingMode): int
    {
        return $this->getPercentageRate()->apply($amountCents, $roundingMode);
    }

    private function applyMultiplier(int $amountCents, string $roundingMode): int
    {
        $multiplier = $this->parseMultiplier();
        $result = $amountCents * $multiplier;

        return match ($roundingMode) {
            'floor' => (int) floor($result),
            'ceil' => (int) ceil($result),
            'half_even' => (int) round($result, 0, PHP_ROUND_HALF_EVEN),
            default => (int) round($result),
        };
    }

    private function applyDivision(int $amountCents, string $roundingMode): int
    {
        $divisor = $this->parseMultiplier();

        if ($divisor === 0.0) {
            return $amountCents;
        }

        $result = $amountCents / $divisor;

        return match ($roundingMode) {
            'floor' => (int) floor($result),
            'ceil' => (int) ceil($result),
            'half_even' => (int) round($result, 0, PHP_ROUND_HALF_EVEN),
            default => (int) round($result, 0, PHP_ROUND_HALF_UP),
        };
    }
}
