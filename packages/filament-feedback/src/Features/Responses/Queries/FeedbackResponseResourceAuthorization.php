<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Responses\Queries;

use AIArmada\FilamentFeedback\Features\Responses\Api\FeedbackResponseResourceAccess;
use AIArmada\FilamentFeedback\Features\Responses\EntryPoints\Filament\Resources\FeedbackResponseResource;

final class FeedbackResponseResourceAuthorization implements FeedbackResponseResourceAccess
{
    public function canViewAny(): bool
    {
        return FeedbackResponseResource::canViewAny();
    }
}
