<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Reminders\Api;

interface ReminderResourceAccess
{
    public function canViewAny(): bool;
}
