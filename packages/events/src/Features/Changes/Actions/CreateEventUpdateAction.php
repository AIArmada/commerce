<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Changes\Actions;

use AIArmada\Events\Features\Changes\Models\EventUpdate;
use AIArmada\Events\Platform\EventWriteGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class CreateEventUpdateAction
{
    /** @param array<string, mixed> $attributes */
    public function handle(array $attributes): EventUpdate
    {
        $eventId = $attributes['event_id'] ?? null;
        $title = $attributes['title'] ?? null;
        $type = $attributes['update_type'] ?? null;

        if (! is_string($eventId) || ! Str::isUuid($eventId) || ! is_string($title) || mb_trim($title) === '' || ! is_string($type) || mb_trim($type) === '') {
            throw new InvalidArgumentException('Event update requires a valid event, title and type.');
        }

        if (! in_array($attributes['visibility'] ?? 'public', ['public', 'private'], true)) {
            throw new InvalidArgumentException('Invalid event update visibility.');
        }

        return DB::transaction(function () use ($eventId, $attributes): EventUpdate {
            EventWriteGuard::findOrFail($eventId, lockForUpdate: true);
            $replacement = $attributes['replacement_event_id'] ?? null;
            if ($replacement !== null) {
                if (! is_string($replacement) || ! Str::isUuid($replacement)) {
                    throw new InvalidArgumentException('Invalid replacement event.');
                }
                EventWriteGuard::findOrFail($replacement);
            }

            $update = new EventUpdate(array_intersect_key($attributes, array_flip([
                'event_id', 'replacement_event_id', 'created_by_type', 'created_by_id',
                'update_type', 'severity', 'message', 'title', 'notes', 'metadata',
                'published_at', 'visibility',
            ])));

            if (! $update->save()) {
                throw new RuntimeException('Event update save was vetoed.');
            }

            return $update;
        });
    }
}
