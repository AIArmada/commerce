<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Analytics\EntryPoints\Filament\Widgets;

use AIArmada\FilamentFeedback\Features\Analytics\Queries\FeedbackDashboardMemo;
use AIArmada\FilamentFeedback\Features\Forms\Api\FeedbackFormResourceAccess;
use AIArmada\FilamentFeedback\Features\Responses\Api\FeedbackResponseResourceAccess;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class FeedbackOverviewWidget extends BaseWidget
{
    public static function canView(): bool
    {
        return app(FeedbackFormResourceAccess::class)->canViewAny() && app(FeedbackResponseResourceAccess::class)->canViewAny();
    }

    protected function getStats(): array
    {
        $overview = app(FeedbackDashboardMemo::class)->dashboard()['overview'];

        return [
            Stat::make('Total Forms', $overview['total_forms']),
            Stat::make('Published Forms', $overview['published_forms']),
            Stat::make('Total Responses', $overview['total_responses']),
            Stat::make('Submitted Responses', $overview['submitted_responses']),
        ];
    }
}
