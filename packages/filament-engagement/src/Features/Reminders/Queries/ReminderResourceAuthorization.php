<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Reminders\Queries;

use AIArmada\FilamentEngagement\Features\Reminders\Api\ReminderResourceAccess;
use AIArmada\FilamentEngagement\Features\Reminders\EntryPoints\Filament\Resources\ReminderResource;

final class ReminderResourceAuthorization implements ReminderResourceAccess
{
    public function canViewAny(): bool
    {
        return ReminderResource::canViewAny();
    }
}
