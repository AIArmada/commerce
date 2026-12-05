<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Support;

final class EventDeletionScope
{
    /** @var list<string> */
    private array $eventIds = [];

    public function whileDeleting(string $eventId, callable $operation): void
    {
        $this->eventIds[] = $eventId;

        try {
            $operation();
        } finally {
            array_pop($this->eventIds);
        }
    }

    public function isDeleting(string $eventId): bool
    {
        return in_array($eventId, $this->eventIds, true);
    }
}
