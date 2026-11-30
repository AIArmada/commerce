<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Analytics\EntryPoints\Filament\Widgets;

use AIArmada\FilamentFeedback\Features\Analytics\Queries\FeedbackDashboardMemo;
use Filament\Widgets\Widget;

final class FeedbackLatestCommentsWidget extends Widget
{
    public static function canView(): bool
    {
        return \AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource::canViewAny() && \AIArmada\FilamentFeedback\Features\Responses\EntryPoints\Filament\Resources\FeedbackResponseResource::canViewAny();
    }

    public function getView(): string
    {
        return 'filament-feedback::widgets.feedback-latest-comments';
    }

    /** @return list<array{id: string, text_value: string}> */
    public function getComments(): array
    {
        return app(FeedbackDashboardMemo::class)->dashboard()['latest_comments'];
    }
}
