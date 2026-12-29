<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\RegistrationMode;
use AIArmada\Events\Events\EventOccurrenceCreated;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Support\ScheduleLifecycle;
use AIArmada\Events\Platform\EventContentNormalizer;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Data\PricingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class CreateEventOccurrenceAction
{
    private const array PROTECTED_ATTRIBUTES = [
        'id',
        'event_id',
        'status',
        'status_reason',
        'published_at',
        'delayed_at',
        'postponed_at',
        'rescheduled_at',
        'cancelled_at',
        'completed_at',
        'archived_at',
        'rescheduled_from_occurrence_id',
        'rescheduled_to_occurrence_id',
        'created_at',
        'updated_at',
    ];

    public function __construct(
        private readonly EventContentNormalizer $contentNormalizer,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(Event $event, array $attributes = []): EventOccurrence
    {
        $event = $this->resolveEventForWrite($event);

        $title = blank($attributes['title'] ?? null)
            ? throw new InvalidArgumentException('Occurrence title is required.')
            : $this->contentNormalizer->normalizeTitle((string) $attributes['title']);

        ScheduleLifecycle::assertTimezone($attributes['timezone'] ?? null);

        $timezone = blank($attributes['timezone'] ?? null)
            ? (blank($event->timezone ?? null) ? (string) config('events.defaults.timezone', 'UTC') : (string) $event->timezone)
            : (string) $attributes['timezone'];

        $startsAt = blank($attributes['starts_at'] ?? null)
            ? CarbonImmutable::now()->addDay()
            : ScheduleLifecycle::parseTime($attributes['starts_at'], 'starts_at', $timezone);

        $endsAt = $this->resolveEndsAt($attributes, $startsAt, $timezone);

        if ($endsAt instanceof CarbonImmutable && $endsAt->lessThanOrEqualTo($startsAt)) {
            throw new InvalidArgumentException('Occurrence end time must be after the start time.');
        }

        $status = blank($attributes['status'] ?? null)
            ? EventOccurrence::SCHEDULED
            : ScheduleLifecycle::assertStatus($attributes['status']);

        Validator::make($attributes, [
            'capacity' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'is_featured' => ['sometimes', 'boolean'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'pricing_mode' => ['sometimes', 'nullable', Rule::enum(PricingMode::class)],
            'registration_mode' => ['sometimes', 'nullable', Rule::enum(RegistrationMode::class)],
            'issue_passes_for_free' => ['sometimes', 'nullable', 'boolean'],
        ])->validate();

        $lifecycleTimestamps = [];

        if (($timestampColumn = ScheduleLifecycle::timestampColumn($status)) !== null) {
            $lifecycleTimestamps[$timestampColumn] = CarbonImmutable::now();
        }

        $slug = blank($attributes['slug'] ?? null)
            ? Str::slug($title)
            : (string) $attributes['slug'];

        $class = ModelResolver::occurrenceClass();
        $fillable = array_values(array_diff((new $class)->getFillable(), self::PROTECTED_ATTRIBUTES));
        $extensionAttributes = Arr::only($attributes, $fillable);

        /** @var EventOccurrence $occurrence */
        $occurrence = $class::query()->create([
            ...$extensionAttributes,
            'event_id' => $event->id,
            'title' => $title,
            'slug' => $slug,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'timezone' => $timezone,
            'status' => $status,
            'visibility' => blank($attributes['visibility'] ?? null)
                ? (blank($event->visibility ?? null) ? Event::PUBLIC : $event->visibility)
                : (string) $attributes['visibility'],
            'delivery_mode' => blank($attributes['delivery_mode'] ?? null)
                ? (blank($event->delivery_mode ?? null) ? EventFormat::InPerson->value : $event->delivery_mode)
                : (string) $attributes['delivery_mode'],
            'capacity' => blank($attributes['capacity'] ?? null)
                ? null
                : (int) $attributes['capacity'],
            ...$lifecycleTimestamps,
            'pricing_mode' => $attributes['pricing_mode'] ?? null,
            'registration_mode' => $attributes['registration_mode'] ?? null,
            'issue_passes_for_free' => $attributes['issue_passes_for_free'] ?? null,
            'metadata' => $attributes['metadata'] ?? null,
        ]);

        DB::afterCommit(static fn () => event(new EventOccurrenceCreated(
            (string) $occurrence->getKey(),
            (string) $occurrence->event_id,
        )));

        return $occurrence;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function resolveEndsAt(array $attributes, CarbonImmutable $startsAt, string $timezone): ?CarbonImmutable
    {
        if (! array_key_exists('ends_at', $attributes) || $attributes['ends_at'] === '') {
            return $startsAt->addHours(2);
        }

        if ($attributes['ends_at'] === null) {
            return null;
        }

        return ScheduleLifecycle::parseTime($attributes['ends_at'], 'ends_at', $timezone);
    }

    private function resolveEventForWrite(Event $event): Event
    {
        $resolved = EventWriteGuard::findOrFail($event->getKey());

        if (! $resolved instanceof Event) {
            throw new InvalidArgumentException('The configured events model must extend the Catalog Event model.');
        }

        return $resolved;
    }
}
