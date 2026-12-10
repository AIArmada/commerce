<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use AIArmada\CommerceSupport\Support\LikeSearch;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

final class SignalCondition
{
    /** @var list<string> */
    public const SUPPORTED_DIRECT_FIELDS = [
        'path', 'url', 'source', 'medium', 'campaign', 'referrer', 'currency',
        'event_name', 'event_category', 'revenue_minor',
    ];

    /** @var list<string> */
    public const SUPPORTED_OPERATORS = [
        'equals', 'not_equals', 'contains', 'starts_with', 'ends_with',
        'greater_than', 'greater_than_or_equal', 'less_than', 'less_than_or_equal', 'in',
    ];

    /** @var list<string> */
    private const NUMERIC_DIRECT_FIELDS = ['revenue_minor'];

    /** @var list<string> */
    private const NUMERIC_OPERATORS = [
        'greater_than', 'greater_than_or_equal', 'less_than', 'less_than_or_equal',
    ];

    public static function isSupportedField(string $field): bool
    {
        return in_array($field, self::SUPPORTED_DIRECT_FIELDS, true) || self::propertySegments($field) !== null;
    }

    public static function isSupportedOperator(string $operator): bool
    {
        return in_array($operator, self::SUPPORTED_OPERATORS, true);
    }

    public static function operatorRequiresNumericComparison(string $operator): bool
    {
        return in_array($operator, self::NUMERIC_OPERATORS, true);
    }

    public static function fieldSupportsNumericComparison(string $field): bool
    {
        return in_array($field, self::NUMERIC_DIRECT_FIELDS, true) || self::isPropertyField($field);
    }

    public static function isPropertyField(string $field): bool
    {
        return self::propertySegments($field) !== null;
    }

    /**
     * @return list<string>|null
     */
    public static function propertySegments(string $field): ?array
    {
        if (! str_starts_with($field, 'properties.')) {
            return null;
        }

        $segments = array_values(array_filter(explode('.', mb_substr($field, mb_strlen('properties.')))));

        if ($segments === []) {
            return null;
        }

        foreach ($segments as $segment) {
            if (! preg_match('/^[A-Za-z0-9_-]+$/', $segment)) {
                return null;
            }
        }

        return $segments;
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<int, array<string, mixed>>|null  $conditions
     */
    public static function matches(array $event, ?array $conditions, string $matchType = 'all'): bool
    {
        if ($conditions === null || $conditions === []) {
            return true;
        }

        if (! in_array($matchType, ['all', 'any'], true)) {
            return false;
        }

        $results = [];

        foreach ($conditions as $condition) {
            if (! is_array($condition)) {
                return false;
            }

            $results[] = self::matchesSingle($event, $condition);
        }

        return $matchType === 'all'
            ? ! in_array(false, $results, true)
            : in_array(true, $results, true);
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $conditions
     */
    public static function applyToQuery(Builder $query, ?array $conditions, string $matchType = 'all'): Builder
    {
        if ($conditions === null || $conditions === []) {
            return $query;
        }

        if (! in_array($matchType, ['all', 'any'], true)) {
            return self::failClosed($query);
        }

        if ($matchType === 'all') {
            foreach ($conditions as $condition) {
                if (! is_array($condition) || ! self::applySingle($query, $condition)) {
                    return self::failClosed($query);
                }
            }

            return $query;
        }

        return $query->where(function (Builder $nestedQuery) use ($conditions): void {
            foreach ($conditions as $index => $condition) {
                if (! is_array($condition)) {
                    self::failClosed($nestedQuery);

                    return;
                }

                $applyCondition = static function (Builder $conditionQuery) use ($condition): void {
                    if (! self::applySingle($conditionQuery, $condition)) {
                        self::failClosed($conditionQuery);
                    }
                };

                if ($index === 0) {
                    $nestedQuery->where($applyCondition);
                } else {
                    $nestedQuery->orWhere($applyCondition);
                }
            }
        });
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $condition
     */
    private static function matchesSingle(array $event, array $condition): bool
    {
        [$field, $operator, $value] = self::normalizedCondition($condition);

        if ($field === null || $operator === null || $value === null || $value === '') {
            return false;
        }

        if (! self::isSupportedField($field) || ! self::isSupportedOperator($operator)) {
            return false;
        }

        if (self::operatorRequiresNumericComparison($operator) && ! self::fieldSupportsNumericComparison($field)) {
            return false;
        }

        $actualValue = self::resolveFieldValue($event, $field);

        if ($operator === 'in') {
            $values = self::inValues($value);

            return $actualValue !== null && in_array((string) $actualValue, $values, true);
        }

        if (self::operatorRequiresNumericComparison($operator)) {
            if (! is_numeric($value) || ! is_numeric($actualValue)) {
                return false;
            }

            if (self::isPropertyField($field)) {
                $segments = self::propertySegments($field);

                if ($segments === null || data_get($event['property_types'] ?? null, implode('.', $segments)) !== 'number') {
                    return false;
                }
            }

            $actualNumber = (float) $actualValue;
            $expectedNumber = (float) $value;

            return match ($operator) {
                'greater_than' => $actualNumber > $expectedNumber,
                'greater_than_or_equal' => $actualNumber >= $expectedNumber,
                'less_than' => $actualNumber < $expectedNumber,
                'less_than_or_equal' => $actualNumber <= $expectedNumber,
                default => false,
            };
        }

        $actualText = $actualValue === null ? null : (string) $actualValue;

        return match ($operator) {
            'equals' => $actualText === $value,
            'not_equals' => $actualText !== null && $actualText !== $value,
            'contains' => $actualText !== null && str_contains($actualText, $value),
            'starts_with' => $actualText !== null && str_starts_with($actualText, $value),
            'ends_with' => $actualText !== null && str_ends_with($actualText, $value),
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $condition
     * @return array{string|null, string|null, string|null}
     */
    private static function normalizedCondition(array $condition): array
    {
        return [
            is_string($condition['field'] ?? null) ? $condition['field'] : null,
            is_string($condition['operator'] ?? null) ? $condition['operator'] : null,
            is_string($condition['value'] ?? null) ? mb_trim($condition['value']) : null,
        ];
    }

    /** @param array<string, mixed> $event */
    private static function resolveFieldValue(array $event, string $field): string | int | float | null
    {
        $propertySegments = self::propertySegments($field);

        if ($propertySegments !== null) {
            $value = data_get($event['properties'] ?? null, implode('.', $propertySegments));

            return is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? $value : null);
        }

        $value = data_get($event, $field);

        return is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? $value : null);
    }

    /**
     * @param  array<string, mixed>  $condition
     */
    private static function applySingle(Builder $query, array $condition): bool
    {
        [$field, $operator, $value] = self::normalizedCondition($condition);

        if ($field === null || $operator === null || $value === null || $value === '') {
            return false;
        }

        if (! self::isSupportedField($field) || ! self::isSupportedOperator($operator)) {
            return false;
        }

        if (self::operatorRequiresNumericComparison($operator) && ! self::fieldSupportsNumericComparison($field)) {
            return false;
        }

        $inValues = self::inValues($value);

        if ($operator === 'in' && $inValues === []) {
            return false;
        }

        $propertySegments = self::propertySegments($field);

        if ($propertySegments !== null) {
            return self::applyProperty($query, $propertySegments, $operator, $value, $inValues);
        }

        match ($operator) {
            'equals' => $query->where($field, $value),
            'not_equals' => $query->where($field, '!=', $value),
            'contains' => LikeSearch::whereLike($query, $field, LikeSearch::contains($value)),
            'starts_with' => LikeSearch::whereLike($query, $field, LikeSearch::startsWith($value)),
            'ends_with' => LikeSearch::whereLike($query, $field, LikeSearch::endsWith($value)),
            'greater_than' => $query->where($field, '>', $value),
            'greater_than_or_equal' => $query->where($field, '>=', $value),
            'less_than' => $query->where($field, '<', $value),
            'less_than_or_equal' => $query->where($field, '<=', $value),
            'in' => $query->whereIn($field, $inValues),
            default => throw new RuntimeException("Unsupported signal event condition operator [{$operator}]."),
        };

        return true;
    }

    /**
     * @param  list<string>  $propertySegments
     * @param  list<string>  $inValues
     */
    private static function applyProperty(Builder $query, array $propertySegments, string $operator, string $value, array $inValues): bool
    {
        $escapedLikeValue = LikeSearch::escape($value);
        $postgresPath = '{' . implode(',', $propertySegments) . '}';

        match ($operator) {
            'equals' => $query->whereRaw('properties #>> CAST(? AS text[]) = ?', [$postgresPath, $value]),
            'not_equals' => $query->whereRaw('properties #>> CAST(? AS text[]) IS NOT NULL', [$postgresPath])->whereRaw('properties #>> CAST(? AS text[]) <> ?', [$postgresPath, $value]),
            'contains' => $query->whereRaw('properties #>> CAST(? AS text[]) ILIKE ?', [$postgresPath, '%' . $escapedLikeValue . '%']),
            'starts_with' => $query->whereRaw('properties #>> CAST(? AS text[]) ILIKE ?', [$postgresPath, $escapedLikeValue . '%']),
            'ends_with' => $query->whereRaw('properties #>> CAST(? AS text[]) ILIKE ?', [$postgresPath, '%' . $escapedLikeValue]),
            'greater_than' => self::applyNumericProperty($query, $postgresPath, '>', $value),
            'greater_than_or_equal' => self::applyNumericProperty($query, $postgresPath, '>=', $value),
            'less_than' => self::applyNumericProperty($query, $postgresPath, '<', $value),
            'less_than_or_equal' => self::applyNumericProperty($query, $postgresPath, '<=', $value),
            'in' => self::applyPropertyIn($query, $postgresPath, $inValues),
            default => throw new RuntimeException("Unsupported signal event condition operator [{$operator}]."),
        };

        return true;
    }

    /**
     * @param  literal-string  $sqlOperator
     */
    private static function applyNumericProperty(Builder $query, string $postgresPath, string $sqlOperator, string $value): void
    {
        if (! is_numeric($value)) {
            self::failClosed($query);

            return;
        }

        $query
            ->whereRaw('property_types #>> CAST(? AS text[]) = ?', [$postgresPath, 'number'])
            ->whereRaw("jsonb_typeof(properties #> CAST(? AS text[])) = 'number'", [$postgresPath]);

        match ($sqlOperator) {
            '>' => $query->whereRaw('(properties #> CAST(? AS text[])) > to_jsonb(CAST(? AS numeric))', [$postgresPath, $value]),
            '>=' => $query->whereRaw('(properties #> CAST(? AS text[])) >= to_jsonb(CAST(? AS numeric))', [$postgresPath, $value]),
            '<' => $query->whereRaw('(properties #> CAST(? AS text[])) < to_jsonb(CAST(? AS numeric))', [$postgresPath, $value]),
            '<=' => $query->whereRaw('(properties #> CAST(? AS text[])) <= to_jsonb(CAST(? AS numeric))', [$postgresPath, $value]),
            default => self::failClosed($query),
        };
    }

    /**
     * @param  list<string>  $values
     */
    private static function applyPropertyIn(Builder $query, string $postgresPath, array $values): void
    {
        if ($values === []) {
            self::failClosed($query);

            return;
        }

        $query->where(function (Builder $nestedQuery) use ($postgresPath, $values): void {
            foreach ($values as $index => $value) {
                if ($index === 0) {
                    $nestedQuery->whereRaw('properties #>> CAST(? AS text[]) = ?', [$postgresPath, $value]);
                } else {
                    $nestedQuery->orWhereRaw('properties #>> CAST(? AS text[]) = ?', [$postgresPath, $value]);
                }
            }
        });
    }

    private static function failClosed(Builder $query): Builder
    {
        return $query->whereRaw('1 = 0');
    }

    /** @return list<string> */
    private static function inValues(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== ''));
    }
}
