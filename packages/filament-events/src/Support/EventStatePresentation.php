<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Support;

use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\OccurrenceStatus;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\RegistrationStatus;

final class EventStatePresentation
{
    public static function occurrenceColor(mixed $state): string
    {
        return match ($state instanceof OccurrenceStatus ? $state::name() : $state) {
            'scheduled' => 'info',
            'published', 'completed', 'live' => 'success',
            'delayed', 'postponed', 'rescheduled' => 'warning',
            'cancelled' => 'danger',
            default => 'gray',
        };
    }

    public static function registrationColor(mixed $state): string
    {
        return match ($state instanceof RegistrationStatus ? $state::name() : $state) {
            'pending', 'waitlisted', 'interested', 'refund_pending' => 'warning',
            'confirmed', 'completed', 'checked_in' => 'success',
            'cancelled', 'rejected', 'refunded', 'no_show', 'expired' => 'danger',
            default => 'gray',
        };
    }
}
