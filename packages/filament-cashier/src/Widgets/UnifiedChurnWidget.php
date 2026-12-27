<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashier\Widgets;

use AIArmada\Cashier\Queries\BillingAnalyticsQuery;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class UnifiedChurnWidget extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return UnifiedSubscriptionResource::canViewAny();
    }

    protected ?string $pollingInterval = '120s';

    protected static ?int $sort = 5;

    protected function getStats(): array
    {
        $counts = app(BillingAnalyticsQuery::class)->cancellations();
        $canceledThisMonth = $counts['current'];
        $canceledLastMonth = $counts['previous'];

        $trend = $canceledLastMonth > 0
            ? round((($canceledThisMonth - $canceledLastMonth) / $canceledLastMonth) * 100)
            : null;

        $increased = $canceledThisMonth > $canceledLastMonth;

        if ($trend === null) {
            $trendIcon = $canceledThisMonth > 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-minus';
            $trendColor = $canceledThisMonth > 0 ? 'danger' : 'gray';
            $trendDescription = $canceledThisMonth > 0
                ? 'Up from none last month'
                : 'No cancellations this or last month';
        } else {
            $trendIcon = $increased ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down';
            $trendColor = $increased ? 'danger' : 'success';
            $trendDescription = $increased
                ? $trend . '% more than last month'
                : abs($trend) . '% less than last month';
        }

        return [
            Stat::make(__('filament-cashier::dashboard.widgets.churn.label'), (string) $canceledThisMonth)
                ->description($trendDescription)
                ->descriptionIcon($trendIcon)
                ->color($trendColor),
        ];
    }
}
