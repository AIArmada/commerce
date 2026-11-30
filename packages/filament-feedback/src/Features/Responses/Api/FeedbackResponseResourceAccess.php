<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Responses\Api;

use AIArmada\FilamentFeedback\Features\Responses\EntryPoints\Filament\Resources\FeedbackResponseResource;

final class FeedbackResponseResourceAccess
{
    public static function canViewAny(): bool
    {
        return FeedbackResponseResource::canViewAny();
    }
}
