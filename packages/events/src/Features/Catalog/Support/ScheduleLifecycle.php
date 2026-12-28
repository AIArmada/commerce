<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Support;

use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\OccurrenceStatus;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ScheduleLifecycle
{
    /** @var array<string, string> */
    private const array TIMESTAMP_COLUMNS = [
        'published' => 'published_at',
        'delayed' => 'delayed_at',
        'postponed' => 'postponed_at',
        'rescheduled' => 'rescheduled_at',
        'cancelled' => 'cancelled_at',
        'completed' => 'completed_at',
        'archived' => 'archived_at',
    ];

    public static function assertStatus(mixed $status): string
    {
        if (! is_string($status) || ! array_key_exists($status, OccurrenceStatus::options())) {
            throw ValidationException::withMessages(['status' => 'The selected schedule status is invalid.']);
        }

        return $status;
    }

    public static function timestampColumn(mixed $status): ?string
    {
        return is_string($status) ? (self::TIMESTAMP_COLUMNS[$status] ?? null) : null;
    }

    public static function parseTime(mixed $value, string $field, ?string $timezone = null): CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::createFromInterface($value)->setTimezone('UTC');
        }

        if (! is_string($value) || mb_trim($value) === '') {
            throw ValidationException::withMessages([$field => 'The selected schedule time is invalid.']);
        }

        try {
            return CarbonImmutable::parse($value, $timezone)->setTimezone('UTC');
        } catch (InvalidFormatException) {
            throw ValidationException::withMessages([$field => 'The selected schedule time is invalid.']);
        }
    }

    public static function assertTimezone(mixed $timezone): void
    {
        if ($timezone === null || $timezone === '') {
            return;
        }

        Validator::make(['timezone' => $timezone], [
            'timezone' => ['required', 'string', 'timezone'],
        ])->validate();
    }

    public static function normalizeSlug(mixed $slug, string $fallback): string
    {
        $normalized = is_string($slug) ? mb_trim($slug) : '';

        if ($normalized === '') {
            $normalized = Str::slug($fallback);
        }

        return $normalized === '' ? 'session' : $normalized;
    }
}
