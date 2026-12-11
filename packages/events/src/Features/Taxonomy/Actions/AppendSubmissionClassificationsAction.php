<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Actions;

use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Platform\EventScopeWriteLock;
use InvalidArgumentException;
use RuntimeException;

final readonly class AppendSubmissionClassificationsAction
{
    public function __construct(private EventScopeWriteLock $scopeLock) {}

    /** @param array<int, array<string, mixed>> $classifications */
    public function handle(Event $event, array $classifications): void
    {
        if ($classifications === []) {
            return;
        }

        $relation = $event->classifications();

        if ($relation->getRelated()->getConnection() !== $event->getConnection()) {
            throw new RuntimeException('Submission classifications require a shared database connection.');
        }

        $this->scopeLock->handle($event);

        foreach ($classifications as $attributes) {
            if (($attributes['event_occurrence_id'] ?? null) !== null || ($attributes['event_session_id'] ?? null) !== null) {
                throw new InvalidArgumentException('Submission classifications must belong to the new event, not an existing occurrence or session.');
            }

            $classification = $relation->create($attributes);

            if (! $classification->exists) {
                throw new RuntimeException('Event classification persistence was cancelled.');
            }
        }
    }
}
