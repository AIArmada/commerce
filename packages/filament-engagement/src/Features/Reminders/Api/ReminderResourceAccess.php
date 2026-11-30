<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Reminders\Api;

use AIArmada\FilamentEngagement\Features\Reminders\EntryPoints\Filament\Resources\ReminderResource;

final class ReminderResourceAccess
{
    public static function canViewAny(): bool
    {
        return ReminderResource::canViewAny();
    }
}
