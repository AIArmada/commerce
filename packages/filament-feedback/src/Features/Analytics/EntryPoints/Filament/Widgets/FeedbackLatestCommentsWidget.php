<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Analytics\EntryPoints\Filament\Widgets;

use AIArmada\FilamentFeedback\Features\Analytics\Queries\FeedbackDashboardMemo;
use AIArmada\FilamentFeedback\Features\Forms\Api\FeedbackFormResourceAccess;
use AIArmada\FilamentFeedback\Features\Responses\Api\FeedbackResponseResourceAccess;
use Filament\Widgets\Widget;

final class FeedbackLatestCommentsWidget extends Widget
{
    /** @var view-string */
    protected string $view = 'filament-feedback::widgets.feedback-latest-comments';

    public static function canView(): bool
    {
        return app(FeedbackFormResourceAccess::class)->canViewAny() && app(FeedbackResponseResourceAccess::class)->canViewAny();
    }

    /** @return list<array{id: string, text_value: string}> */
    public function getComments(): array
    {
        return app(FeedbackDashboardMemo::class)->dashboard()['latest_comments'];
    }
}
