<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Api\EventCreationData;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventRole;
use AIArmada\Events\Features\Catalog\Support\ScheduleLifecycle;
use AIArmada\Events\Features\Taxonomy\Actions\AppendSubmissionClassificationsAction;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class CreateEventFromSubmissionAction
{
    private const array INVOLVEMENT_FIELDS = [
        'display_name',
        'involveable_type', 'involveable_id',
        'event_occurrence_id', 'event_session_id',
        'event_role_id', 'role_code',
        'status', 'visibility',
        'prominence', 'is_featured', 'is_primary',
        'starts_at', 'ends_at',
        'notes', 'sort_order', 'metadata',
    ];

    public function handle(EventCreationData $data): string
    {
        $owner = $this->resolveOwnerModel($data->ownerType, $data->ownerId);
        $eventClass = ModelResolver::eventClass();
        $connection = (new $eventClass)->getConnection();

        return OwnerContext::withOwner($owner, fn (): string => $connection->transaction(function () use ($data, $eventClass): string {
            $event = $eventClass::query()->create([
                'title' => $data->title,
                'slug' => $this->uniqueSlug($eventClass, $data->title),
                'summary' => $data->summary,
                'description' => $data->description,
                'type' => $data->type,
                'status' => $data->status,
                'visibility' => $data->visibility,
                'delivery_mode' => $data->deliveryMode,
                'timezone' => $data->timezone,
            ]);

            if (! $event instanceof Event || ! $event->exists) {
                throw new RuntimeException('Event creation was cancelled.');
            }

            $occurrenceId = null;

            if ($data->startsAt !== null) {
                $startsAt = ScheduleLifecycle::parseTime($data->startsAt, 'starts_at', $data->timezone);
                $endsAt = $data->endsAt !== null
                    ? ScheduleLifecycle::parseTime($data->endsAt, 'ends_at', $data->timezone)
                    : $startsAt->addHours(2);

                $occurrence = $event->occurrences()->create([
                    'title' => $data->title,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'timezone' => $data->timezone,
                    'status' => 'scheduled',
                    'visibility' => $event->visibility,
                ]);

                $occurrenceId = (string) $occurrence->getKey();
            }

            foreach ($data->involvements as $involvement) {
                $event->involvements()->create($this->involvementAttributes($involvement, $occurrenceId));
            }

            app(AppendSubmissionClassificationsAction::class)->handle($event, $data->classifications);

            return (string) $event->getKey();
        }));
    }

    /**
     * @param  class-string<Model>  $eventClass
     */
    private function uniqueSlug(string $eventClass, string $title): string
    {
        $base = Str::slug($title);
        $base = $base === '' ? 'event' : $base;
        $candidate = $base;
        $suffix = 2;

        while ($eventClass::query()->where('slug', $candidate)->exists()) {
            $candidate = $base . '-' . $suffix;
            $suffix++;
        }

        return $candidate;
    }

    /**
     * @return array<string, mixed>
     */
    private function involvementAttributes(mixed $involvement, ?string $occurrenceId): array
    {
        if (! is_array($involvement)) {
            throw new InvalidArgumentException('Submission involvements must be arrays.');
        }

        $attributes = Arr::only($involvement, self::INVOLVEMENT_FIELDS);

        if (($attributes['event_occurrence_id'] ?? null) !== null
            && (! is_string($attributes['event_occurrence_id']) || $attributes['event_occurrence_id'] !== $occurrenceId)) {
            throw new InvalidArgumentException('Submission involvements must reference the created event occurrence.');
        }

        if (($attributes['event_session_id'] ?? null) !== null) {
            throw new InvalidArgumentException('Submission involvements cannot reference existing sessions.');
        }

        if (($attributes['event_role_id'] ?? null) !== null) {
            $roleId = $attributes['event_role_id'];

            if (! is_string($roleId) || ! Str::isUuid($roleId) || ! EventRole::query()->whereKey($roleId)->exists()) {
                throw new InvalidArgumentException('Submission involvements must reference a valid event role.');
            }
        }

        return $attributes;
    }

    private function resolveOwnerModel(string $type, string $id): Model
    {
        $ownerClass = Relation::getMorphedModel($type) ?? $type;

        if (! is_a($ownerClass, Model::class, true)) {
            throw new InvalidArgumentException(sprintf('The submission target type [%s] is not an Eloquent model.', $type));
        }

        $owner = $ownerClass::query()->find($id);

        if (! $owner instanceof Model) {
            throw new InvalidArgumentException(sprintf('The submission target [%s:%s] could not be resolved.', $type, $id));
        }

        return $owner;
    }
}
