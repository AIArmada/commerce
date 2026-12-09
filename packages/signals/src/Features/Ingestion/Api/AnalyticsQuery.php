<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use InvalidArgumentException;

final readonly class AnalyticsQuery
{
    public const array METRICS = ['count', 'visitors', 'sessions', 'conversions', 'conversion_rate', 'distinct', 'sum', 'avg', 'min', 'max', 'median', 'percentile'];

    public const array DIMENSIONS = ['day', 'event_name', 'event_category', 'tracked_property_id', 'path', 'source', 'medium', 'campaign', 'currency'];

    public const array NUMERIC_FIELDS = ['active_duration_milliseconds', 'revenue_minor', 'refunded_minor', 'net_revenue_minor'];

    /**
     * @param list<string> $eventNames
     * @param list<string> $dimensions
     * @param list<array{field: string, operator: string, value: string}> $conditions
     */
    public function __construct(
        public string $from,
        public string $until,
        public ?string $propertyId = null,
        public ?string $segmentId = null,
        public array $eventNames = [],
        public string $metric = 'count',
        public ?string $field = null,
        public array $dimensions = [],
        public array $conditions = [],
        public float $percentile = 95.0,
        public int $limit = 100,
    ) {
        if (! self::validDate($from) || ! self::validDate($until) || $from > $until
            || (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($until))->days > 365) {
            throw new InvalidArgumentException('Analytics requires an ordered calendar range of at most 366 days.');
        }

        if (! in_array($metric, self::METRICS, true) || $limit < 1 || $limit > 500
            || ! is_finite($percentile) || $percentile < 0 || $percentile > 100) {
            throw new InvalidArgumentException('Invalid analytics metric, percentile or result limit.');
        }

        if (! array_is_list($dimensions) || count($dimensions) > 2 || count(array_unique($dimensions)) !== count($dimensions)) {
            throw new InvalidArgumentException('Analytics supports at most two distinct dimensions.');
        }

        foreach ($dimensions as $dimension) {
            if (! in_array($dimension, self::DIMENSIONS, true)) {
                throw new InvalidArgumentException('Unsupported analytics dimension.');
            }
        }

        if (in_array('day', $dimensions, true) && $propertyId === null) {
            throw new InvalidArgumentException('A daily time series requires a tracked property.');
        }

        if (! array_is_list($eventNames) || count($eventNames) > 50 || ! array_is_list($conditions) || count($conditions) > 20) {
            throw new InvalidArgumentException('Analytics event and condition limits exceeded.');
        }

        foreach ($eventNames as $name) {
            if ($name === '' || mb_strlen($name, '8bit') > 255 || preg_match('/\p{Cc}/u', $name) !== 0) {
                throw new InvalidArgumentException('Invalid analytics event name.');
            }
        }

        if ($metric === 'distinct') {
            if ($field === null || $field === 'day' || ! in_array($field, self::DIMENSIONS, true)) {
                throw new InvalidArgumentException('Distinct requires an allowed event dimension.');
            }
        } elseif (in_array($metric, ['sum', 'avg', 'min', 'max', 'median', 'percentile'], true)) {
            if ($field === null || (! in_array($field, self::NUMERIC_FIELDS, true) && preg_match('/\Aproperties\.[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+){0,7}\z/', $field) !== 1)) {
                throw new InvalidArgumentException('A numeric analytics metric requires an allowed numeric field.');
            }

            if (in_array($field, ['revenue_minor', 'refunded_minor', 'net_revenue_minor'], true)
                && $propertyId === null && ! in_array('currency', $dimensions, true)) {
                throw new InvalidArgumentException('Monetary analytics requires a property or a currency breakdown.');
            }
        } elseif ($field !== null) {
            throw new InvalidArgumentException('This analytics metric does not accept a field.');
        }
    }

    private static function validDate(string $date): bool
    {
        return preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) === 1
            && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
