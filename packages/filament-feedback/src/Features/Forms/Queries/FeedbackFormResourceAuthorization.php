<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Forms\Queries;

use AIArmada\FilamentFeedback\Features\Forms\Api\FeedbackFormResourceAccess;
use AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource;

final class FeedbackFormResourceAuthorization implements FeedbackFormResourceAccess
{
    public function canViewAny(): bool
    {
        return FeedbackFormResource::canViewAny();
    }
}
