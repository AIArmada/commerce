<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Actions;

use AIArmada\Events\Features\Taxonomy\Models\EventClassification;

final readonly class AttachClassificationToEventAction
{
    /** @param array<string, mixed> $data */
    public function handle(string $eventId, array $data): string
    {
        $classification = EventClassification::query()->create([
            ...$data,
            'event_id' => $eventId,
        ]);

        return (string) $classification->getKey();
    }
}
