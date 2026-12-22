<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Widgets;

use AIArmada\FilamentSignals\Features\Configuration\Api\TrackedPropertyResourceAccess;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns\FormatsSignalsReportValues;
use AIArmada\FilamentSignals\Features\Reporting\Support\DashboardScope;
use AIArmada\FilamentSignals\Platform\SignalsUiConfig;
use AIArmada\Signals\Features\Reporting\Api\DashboardRead;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class SignalsStatsWidget extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return app(TrackedPropertyResourceAccess::class)->canViewAny();
    }

    use FormatsSignalsReportValues;
    use InteractsWithPageFilters;

    protected ?string $pollingInterval = null;

    protected int | string | array $columnSpan = 'full';

    protected function getHeading(): string
    {
        return 'Performance overview';
    }

    protected function getDescription(): string
    {
        $scope = DashboardScope::fromFilters($this->pageFilters);
        $anonymousAnalytics = config('signals.features.privacy.consent_mode') === 'anonymous_analytics'
            && ! (bool) config('signals.integrations.browser.consent.enabled', false);
        $activityLabel = $anonymousAnalytics ? 'Projected activity' : 'Projected, consented activity';

        return $scope->label() . ' · Property-local calendar dates. ' . $activityLabel . '; alert counts reflect current state.'
            . ($scope->compare ? ' Compared with ' . $scope->previous()->label() . '.' : '');
    }

    protected function getStats(): array
    {
        $scope = DashboardScope::fromFilters($this->pageFilters);
        $read = app(DashboardRead::class);
        $summary = $read->summary($scope->property, $scope->from, $scope->to);
        $previousScope = $scope->previous();
        $previous = $scope->compare ? $read->summary($previousScope->property, $previousScope->from, $previousScope->to) : null;
        $outcomesLabel = SignalsUiConfig::outcomesLabel();
        $distinctUnavailable = 'Requested period includes pruned raw telemetry';

        $stats = [
            Stat::make('Tracked Properties', number_format($summary['tracked_properties']))
                ->description('Sites and apps under analysis')
                ->color('primary'),
            Stat::make('Active Alert Rules', number_format($summary['active_alert_rules']))
                ->description('Threshold monitors currently enabled')
                ->color('danger'),
            Stat::make('Unread Alerts', number_format($summary['unread_alerts']))
                ->description('Signals needing operator attention')
                ->color('danger'),
            Stat::make('Identities', $summary['identities'] === null ? 'Unavailable' : number_format($summary['identities']))
                ->description($summary['identities'] === null ? $distinctUnavailable : 'Identities with recorded activity')
                ->color('success'),
            Stat::make('Visitors', $summary['visitors'] === null ? 'Unavailable' : number_format($summary['visitors']))
                ->description($summary['visitors'] === null ? $distinctUnavailable : 'Distinct property-scoped visitor actors' . $this->change($summary['visitors'], $previous['visitors'] ?? null, $scope->compare))
                ->color('success'),
            Stat::make('Page Views', number_format($summary['page_views']))
                ->description('Recorded web page views')
                ->color('info'),
            Stat::make('Screen Views', number_format($summary['screen_views']))
                ->description('Recorded application screen views')
                ->color('info'),
            Stat::make('Bounced Sessions', number_format($summary['bounced_sessions']))
                ->description('Sessions with a recorded bounce marker')
                ->color('warning'),
            Stat::make('Engaged Sessions', number_format($summary['engaged_sessions']))
                ->description(number_format($summary['engagement_rate'], 2) . '% engagement rate' . $this->change($summary['sessions'] > 0 ? $summary['engagement_rate'] : null, ($previous['sessions'] ?? 0) > 0 ? $previous['engagement_rate'] : null, $scope->compare, true))
                ->color('success'),
            Stat::make('Conversion Rate', $summary['conversion_rate'] === null ? 'Unavailable' : number_format($summary['conversion_rate'], 2) . '%')
                ->description($summary['conversion_rate'] === null ? $distinctUnavailable : 'Distinct converted visitors divided by distinct visitors' . $this->change($summary['visitors'] === 0 ? null : $summary['conversion_rate'], ($previous['visitors'] ?? 0) > 0 ? ($previous['conversion_rate'] ?? null) : null, $scope->compare, true))
                ->color('success'),
            Stat::make('Active Duration', number_format($summary['active_duration_milliseconds'] / 1000, 2) . ' s')
                ->description('Measured activity, not elapsed session time')
                ->color('info'),
            Stat::make('Sessions', number_format($summary['sessions']))
                ->description('Sessions in the active range' . $this->change($summary['sessions'], $previous['sessions'] ?? null, $scope->compare))
                ->color('warning'),
            Stat::make('Events', number_format($summary['events']))
                ->description('Captured interactions' . $this->change($summary['events'], $previous['events'] ?? null, $scope->compare))
                ->color('info'),
            Stat::make($outcomesLabel, number_format($summary['conversions']))
                ->description('Events in the conversion category' . $this->change($summary['conversions'], $previous['conversions'] ?? null, $scope->compare))
                ->color('success'),
        ];

        if (config('signals.features.monetary.enabled', true)) {
            $stats[] = Stat::make(
                SignalsUiConfig::monetaryValueLabel(),
                $this->formatRevenue($summary['revenue'] ?? $summary['revenue_minor'] ?? 0, $summary['currency'] ?? null),
            )
                ->description('Gross tracked monetary value in range')
                ->color('warning');
            $stats[] = Stat::make(
                'Refunds',
                $this->formatRevenue($summary['refunded'] ?? $summary['refunded_minor'] ?? 0, $summary['currency'] ?? null),
            )->color('warning');
            $stats[] = Stat::make(
                'Net ' . SignalsUiConfig::monetaryValueLabel(),
                $this->formatRevenue($summary['net_revenue'] ?? $summary['net_revenue_minor'] ?? 0, $summary['currency'] ?? null),
            )->color('success');
        }

        $priority = ['Visitors', 'Conversion Rate', $outcomesLabel, 'Engaged Sessions', 'Sessions', 'Net ' . SignalsUiConfig::monetaryValueLabel()];
        usort($stats, static function (Stat $left, Stat $right) use ($priority): int {
            $rank = static function (Stat $stat) use ($priority): int {
                $index = array_search($stat->getLabel(), $priority, true);

                return $index === false ? count($priority) : $index;
            };

            return $rank($left) <=> $rank($right);
        });

        return $stats;
    }

    private function change(int | float | null $current, int | float | null $previous, bool $compare, bool $rate = false): string
    {
        if (! $compare) {
            return '';
        }

        if ($current === null || $previous === null) {
            return ' · Comparison unavailable';
        }

        if ($rate) {
            $delta = $current - $previous;

            return ' · ' . ($delta > 0 ? '+' : '') . number_format($delta, 2) . ' pp vs previous';
        }

        if ($previous <= 0) {
            return $current === 0 || $current === 0.0 ? ' · No change' : ' · No prior baseline';
        }

        $delta = 100 * ($current - $previous) / $previous;

        return ' · ' . ($delta > 0 ? '+' : '') . number_format($delta, 1) . '% vs previous';
    }
}
