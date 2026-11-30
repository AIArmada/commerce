<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Forms\Api;

interface FeedbackFormResourceAccess
{
    public function canViewAny(): bool;
}
