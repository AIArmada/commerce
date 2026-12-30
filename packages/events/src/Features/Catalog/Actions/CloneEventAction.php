<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Events\Data\ScheduleKind;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Platform\EventContentNormalizer;
use AIArmada\Events\Platform\EventWriteGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class CloneEventAction
{
    public function __construct(
        private readonly EventContentNormalizer $contentNormalizer,
        private readonly CloneEventOccurrenceAction $cloneOccurrence,
        private readonly CloneEventContentsAction $cloneContents,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function handle(Event $event, array $options = []): Event
    {
        $event = EventWriteGuard::findOrFail($event);

        if (! $event instanceof Event) {
            throw new InvalidArgumentException('The configured events model must extend the Catalog Event model.');
        }

        $cloneOccurrences = $options['clone_occurrences'] ?? false;
        $relations = $this->relations($options);

        return DB::transaction(function () use ($event, $options, $cloneOccurrences, $relations): Event {
            $title = blank($options['title'] ?? null)
                ? $event->title . ' (Copy)'
                : $this->contentNormalizer->normalizeTitle((string) $options['title']);

            $ownerConfig = OwnerScopeConfigFactory::forModelClass($event::class);
            $scheduleKind = $event->getAttribute('schedule_kind');
            $clone = $event->newInstance();
            $clone->forceFill([
                $ownerConfig->ownerTypeColumn => $event->getAttribute($ownerConfig->ownerTypeColumn),
                $ownerConfig->ownerIdColumn => $event->getAttribute($ownerConfig->ownerIdColumn),
                'created_by_type' => $options['created_by_type'] ?? $event->created_by_type,
                'created_by_id' => $options['created_by_id'] ?? $event->created_by_id,
                'title' => $title,
                'slug' => blank($options['slug'] ?? null)
                    ? Str::slug($title) . '-' . Str::random(6)
                    : (string) $options['slug'],
                'summary' => array_key_exists('summary', $options)
                    ? $this->contentNormalizer->normalizeSummary($options['summary'] !== null ? (string) $options['summary'] : null)
                    : $this->contentNormalizer->normalizeSummary($event->summary),
                'description' => array_key_exists('description', $options)
                    ? $this->contentNormalizer->normalizeDescription($options['description'] !== null ? (string) $options['description'] : null)
                    : $this->contentNormalizer->normalizeDescription($event->description),
                'type' => $event->type,
                'schedule_kind' => $scheduleKind instanceof ScheduleKind ? $scheduleKind->value : ScheduleKind::Single->value,
                'status' => 'draft',
                'visibility' => $options['visibility'] ?? $event->visibility,
                'delivery_mode' => $event->delivery_mode,
                'timezone' => $event->timezone,
                'default_venue_id' => $event->default_venue_id,
                'pricing_mode' => $event->pricing_mode,
                'registration_mode' => $event->registration_mode,
                'issue_passes_for_free' => $event->issue_passes_for_free,
                'metadata' => array_key_exists('metadata', $options) ? $options['metadata'] : $event->metadata,
            ])->save();

            $this->cloneContents->handle(
                sourceEventId: $event->getKey(),
                targetEventId: $clone->getKey(),
                relations: $relations,
                options: $options,
            );

            if ($cloneOccurrences) {
                $event->loadMissing('occurrences');

                foreach ($event->occurrences as $occurrence) {
                    $this->cloneOccurrence->handle($occurrence, [
                        ...$options,
                        'target_event_id' => $clone->getKey(),
                        'clone_sessions' => true,
                    ]);
                }
            }

            return $clone;
        });
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<int, string>|null
     */
    private function relations(array $options): ?array
    {
        $relations = $options['relations'] ?? null;

        if ($relations === null) {
            return null;
        }

        if (! is_array($relations)) {
            throw new InvalidArgumentException('Clone relations must be a list of relation names.');
        }

        foreach ($relations as $relation) {
            if (! is_string($relation)) {
                throw new InvalidArgumentException('Clone relations must be a list of relation names.');
            }
        }

        return array_values($relations);
    }
}
