<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Responses\Api;

interface FeedbackResponseResourceAccess
{
    public function canViewAny(): bool;
}
