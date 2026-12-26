<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;

enum SignalsDateRangePreset: string
{
    case Today = 'today';
    case Yesterday = 'yesterday';
    case Last7Days = 'last7days';
    case ThisWeek = 'this_week';
    case LastWeek = 'last_week';
    case Last30Days = 'last30days';
    case ThisMonth = 'this_month';
    case LastMonth = 'last_month';
    case Last90Days = 'last90days';
    case ThisQuarter = 'this_quarter';
    case LastQuarter = 'last_quarter';
    case ThisYear = 'this_year';
    case LastYear = 'last_year';

    public function label(): string
    {
        return match ($this) {
            self::Today => 'Today',
            self::Yesterday => 'Yesterday',
            self::Last7Days => 'Last 7 days',
            self::ThisWeek => 'This week',
            self::LastWeek => 'Last week',
            self::Last30Days => 'Last 30 days',
            self::ThisMonth => 'This month',
            self::LastMonth => 'Last month',
            self::Last90Days => 'Last 90 days',
            self::ThisQuarter => 'This quarter',
            self::LastQuarter => 'Last quarter',
            self::ThisYear => 'This year',
            self::LastYear => 'Last year',
        };
    }

    /**
     * @return array{from: string, to: string}
     */
    public function resolve(?CarbonImmutable $now = null): array
    {
        $today = ($now ?? CarbonImmutable::now())->startOfDay();

        [$from, $to] = match ($this) {
            self::Today => [$today, $today],
            self::Yesterday => [$today->subDay(), $today->subDay()],
            self::Last7Days => [$today->subDays(6), $today],
            self::ThisWeek => [$today->startOfWeek(CarbonInterface::MONDAY), $today],
            self::LastWeek => [
                $today->subWeek()->startOfWeek(CarbonInterface::MONDAY),
                $today->subWeek()->endOfWeek(CarbonInterface::SUNDAY),
            ],
            self::Last30Days => [$today->subDays(29), $today],
            self::ThisMonth => [$today->startOfMonth(), $today],
            self::LastMonth => [
                $today->subMonthNoOverflow()->startOfMonth(),
                $today->subMonthNoOverflow()->endOfMonth(),
            ],
            self::Last90Days => [$today->subDays(89), $today],
            self::ThisQuarter => [$today->firstOfQuarter(), $today],
            self::LastQuarter => [
                $today->firstOfQuarter()->subDay()->firstOfQuarter(),
                $today->firstOfQuarter()->subDay(),
            ],
            self::ThisYear => [$today->startOfYear(), $today],
            self::LastYear => [
                $today->subYearNoOverflow()->startOfYear(),
                $today->subYearNoOverflow()->endOfYear(),
            ],
        };

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
        ];
    }

    public function supportsMaxDays(int $maxDays): bool
    {
        return match ($this) {
            self::ThisQuarter, self::LastQuarter => $maxDays >= 92,
            self::ThisYear, self::LastYear => $maxDays >= 366,
            default => true,
        };
    }

    /**
     * @return list<self>
     */
    public static function casesForMaxDays(int $maxDays = SignalsReportStateSanitizer::MAX_DATE_RANGE_DAYS): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $preset): bool => $preset->supportsMaxDays($maxDays),
        ));
    }

    /**
     * @return array<string, string>
     */
    public static function options(int $maxDays = SignalsReportStateSanitizer::MAX_DATE_RANGE_DAYS): array
    {
        $options = [];

        foreach (self::casesForMaxDays($maxDays) as $preset) {
            $options[$preset->value] = $preset->label();
        }

        return $options;
    }

    /**
     * @param  callable(self): bool  $apply
     */
    public static function actionGroup(callable $apply, int $maxDays = SignalsReportStateSanitizer::MAX_DATE_RANGE_DAYS): ActionGroup
    {
        $actions = array_map(
            static fn (self $preset): Action => Action::make($preset->value)
                ->label($preset->label())
                ->action(static fn (): bool => $apply($preset)),
            self::casesForMaxDays($maxDays),
        );

        return ActionGroup::make($actions)
            ->label('Date presets')
            ->button()
            ->outlined();
    }
}
