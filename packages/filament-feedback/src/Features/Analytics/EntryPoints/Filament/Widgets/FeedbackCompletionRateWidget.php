<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Analytics\EntryPoints\Filament\Widgets;

use AIArmada\FilamentFeedback\Features\Analytics\Queries\FeedbackDashboardMemo;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class FeedbackCompletionRateWidget extends BaseWidget
{
    public static function canView(): bool
    {
        return \AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource::canViewAny() && \AIArmada\FilamentFeedback\Features\Responses\EntryPoints\Filament\Resources\FeedbackResponseResource::canViewAny();
    }

    protected function getStats(): array
    {
        $completionRate = app(FeedbackDashboardMemo::class)->dashboard()['completion_rate'];

        return [
            Stat::make('Completion Rate', number_format((float) $completionRate, 1) . '%'),
        ];
    }
}
