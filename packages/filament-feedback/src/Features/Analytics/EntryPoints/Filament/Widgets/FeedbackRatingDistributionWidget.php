<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Analytics\EntryPoints\Filament\Widgets;

use AIArmada\FilamentFeedback\Features\Analytics\Queries\FeedbackDashboardMemo;
use AIArmada\FilamentFeedback\Features\Forms\Api\FeedbackFormResourceAccess;
use AIArmada\FilamentFeedback\Features\Responses\Api\FeedbackResponseResourceAccess;
use Filament\Widgets\ChartWidget;

final class FeedbackRatingDistributionWidget extends ChartWidget
{
    public static function canView(): bool
    {
        return app(FeedbackFormResourceAccess::class)->canViewAny() && app(FeedbackResponseResourceAccess::class)->canViewAny();
    }

    protected function getData(): array
    {
        $distribution = app(FeedbackDashboardMemo::class)->dashboard()['rating_distribution'];

        return [
            'datasets' => [
                [
                    'label' => 'Ratings',
                    'data' => array_values($distribution),
                ],
            ],
            'labels' => array_map(fn ($k) => (string) $k, array_keys($distribution)),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
