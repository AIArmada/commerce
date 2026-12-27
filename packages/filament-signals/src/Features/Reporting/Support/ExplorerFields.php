<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\Support;

use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\EventCatalog;
use AIArmada\Signals\Support\SignalCondition;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Support\Str;

final class ExplorerFields
{
    public const int BREAKDOWN_LIMIT = 20;

    /** @param array{rows: list<array{dimensions: array<string, mixed>}>, truncated: bool} $result */
    public static function needsResultsTable(array $result): bool
    {
        return $result['rows'] === []
            || $result['truncated']
            || count($result['rows']) > self::BREAKDOWN_LIMIT
            || array_keys($result['rows'][0]['dimensions']) === ['day'];
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'event_names' => [],
            'metric' => 'count',
            'field' => null,
            'dimensions' => ['event_name'],
            'percentile' => 95,
            'limit' => 100,
            'conditions' => [],
        ];
    }

    /** @param array<string, mixed> $settings */
    public static function isMonetarySettings(array $settings): bool
    {
        $metric = $settings['metric'] ?? 'count';
        $field = $settings['field'] ?? null;

        return in_array($metric, ['sum', 'avg', 'min', 'max', 'median', 'percentile'], true)
            && in_array($field, ['revenue_minor', 'refunded_minor', 'net_revenue_minor'], true);
    }

    /** @return list<Component> */
    public static function schema(string $prefix = ''): array
    {
        $options = self::options(...);

        return [
            TagsInput::make($prefix . 'event_names')->label('Event names')->suggestions(fn (): array => array_keys(app(EventCatalog::class)->definitions()))->helperText('Leave empty for all events. Event ratio: enter numerator event, then denominator event; omit event name/category breakdowns.'),
            Select::make($prefix . 'metric')->options($options(AnalyticsQuery::METRICS))->default('count')->required()->helperText('Frequency is events per visitor. DAU/WAU and DAU/MAU require a single property, no breakdown, and exactly 7 or 30 days respectively.'),
            TextInput::make($prefix . 'field')->maxLength(255)->helperText('For distinct or numeric metrics only, e.g. properties.duration.'),
            Select::make($prefix . 'dimensions')->multiple()->options($options(AnalyticsQuery::DIMENSIONS))->default(['event_name'])->maxItems(2),
            TextInput::make($prefix . 'percentile')->numeric()->minValue(0)->maxValue(100)->default(95),
            TextInput::make($prefix . 'limit')->integer()->minValue(1)->maxValue(500)->default(100)->required(),
            Repeater::make($prefix . 'conditions')->defaultItems(0)->schema([
                TextInput::make('field')->required()->maxLength(255),
                Select::make('operator')->options($options(SignalCondition::SUPPORTED_OPERATORS))->required(),
                TextInput::make('value')->required()->maxLength(1024),
            ])->maxItems(20)->columns(3)->columnSpanFull(),
        ];
    }

    /** @param list<string> $values
     * @return array<string, string>
     */
    private static function options(array $values): array
    {
        return array_combine($values, array_map(static fn (string $value): string => Str::headline($value), $values));
    }
}
