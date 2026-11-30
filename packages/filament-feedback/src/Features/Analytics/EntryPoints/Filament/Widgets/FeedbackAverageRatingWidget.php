<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Analytics\EntryPoints\Filament\Widgets;

use AIArmada\FilamentFeedback\Features\Analytics\Queries\FeedbackDashboardMemo;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class FeedbackAverageRatingWidget extends BaseWidget
{
    public static function canView(): bool
    {
        return \AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource::canViewAny() && \AIArmada\FilamentFeedback\Features\Responses\EntryPoints\Filament\Resources\FeedbackResponseResource::canViewAny();
    }

    protected function getStats(): array
    {
        $avg = app(FeedbackDashboardMemo::class)->dashboard()['average_rating'];

        return [
            Stat::make('Average Rating', $avg !== null ? number_format((float) $avg, 2) : 'N/A'),
        ];
    }
}
