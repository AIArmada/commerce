<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Support;

use Spatie\ModelStates\State;

final class EventStatePresentation
{
    public static function occurrenceColor(mixed $state): string
    {
        return match (self::stateName($state)) {
            'scheduled' => 'info',
            'published', 'completed', 'live' => 'success',
            'delayed', 'postponed', 'rescheduled' => 'warning',
            'cancelled' => 'danger',
            default => 'gray',
        };
    }

    public static function registrationColor(mixed $state): string
    {
        return match (self::stateName($state)) {
            'pending', 'waitlisted', 'interested', 'refund_pending' => 'warning',
            'confirmed', 'completed', 'checked_in' => 'success',
            'cancelled', 'rejected', 'refunded', 'no_show', 'expired' => 'danger',
            default => 'gray',
        };
    }

    public static function canTransition(mixed $state, string $targetState): bool
    {
        return $state instanceof State && $state->canTransitionTo($targetState);
    }

    private static function stateName(mixed $state): string
    {
        if (is_string($state)) {
            return $state;
        }

        if ($state instanceof State) {
            return $state->getValue();
        }

        return '';
    }
}
