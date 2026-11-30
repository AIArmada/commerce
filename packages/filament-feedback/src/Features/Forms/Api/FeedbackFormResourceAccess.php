<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Forms\Api;

use AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource;

final class FeedbackFormResourceAccess
{
    public static function canViewAny(): bool
    {
        return FeedbackFormResource::canViewAny();
    }
}
