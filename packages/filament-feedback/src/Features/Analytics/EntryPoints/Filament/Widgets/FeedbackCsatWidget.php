<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Analytics\EntryPoints\Filament\Widgets;

use AIArmada\FilamentFeedback\Features\Analytics\Queries\FeedbackDashboardMemo;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class FeedbackCsatWidget extends BaseWidget
{
    public static function canView(): bool
    {
        return \AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource::canViewAny() && \AIArmada\FilamentFeedback\Features\Responses\EntryPoints\Filament\Resources\FeedbackResponseResource::canViewAny();
    }

    protected function getStats(): array
    {
        $csat = app(FeedbackDashboardMemo::class)->dashboard()['csat'];

        return [
            Stat::make('CSAT', $csat->score !== null
                ? number_format($csat->score, 1) . '%'
                : 'N/A'),
        ];
    }
}
