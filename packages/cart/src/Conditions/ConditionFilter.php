<?php

declare(strict_types=1);

namespace AIArmada\Cart\Conditions;

use AIArmada\Cart\Conditions\Enums\ConditionFilterOperator;
use Illuminate\Contracts\Support\Arrayable;
use InvalidArgumentException;
use JsonSerializable;

final class ConditionFilter implements Arrayable, JsonSerializable
{
    public function __construct(
        public readonly string $field,
        public readonly ConditionFilterOperator $operator,
        public readonly mixed $value
    ) {
        if (mb_trim($field) === '') {
            throw new InvalidArgumentException('Filter field cannot be empty.');
        }

        if ($this->operator->requiresArrayValue() && ! is_array($value)) {
            throw new InvalidArgumentException('Operator ' . $this->operator->value . ' expects an array value.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        if (! is_string($data['field'] ?? null)) {
            throw new InvalidArgumentException('Filter field is required and must be a string.');
        }

        if (! is_string($data['operator'] ?? null)) {
            throw new InvalidArgumentException('Filter operator is required and must be a string.');
        }

        return new self(
            $data['field'],
            ConditionFilterOperator::fromString($data['operator']),
            $data['value'] ?? null
        );
    }

    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'operator' => $this->operator->value,
            'value' => $this->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function toDslToken(): string
    {
        $value = $this->formatValueForDsl($this->value);

        return "{$this->field}{$this->operator->toDslToken()}{$value}";
    }

    private function formatValueForDsl(mixed $value): string
    {
        if (is_array($value)) {
            $items = array_map(fn ($item) => $this->formatScalarValue($item), $value);

            return '[' . implode(',', $items) . ']';
        }

        return $this->formatScalarValue($value);
    }

    private function formatScalarValue(mixed $value): string
    {
        if (is_string($value)) {
            if ($value === '') {
                return "''";
            }

            if (preg_match('/^[A-Za-z0-9_\-.]+$/', $value) === 1) {
                return $value;
            }

            return '"' . addcslashes($value, '"\\') . '"';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return 'null';
        }

        if (is_numeric($value)) {
            return (string) $value;
        }

        return json_encode($value, JSON_THROW_ON_ERROR);
    }
}
