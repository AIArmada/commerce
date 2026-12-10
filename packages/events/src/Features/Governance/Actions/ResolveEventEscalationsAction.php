<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Governance\Actions;

use AIArmada\Events\Features\Governance\Models\EventEscalation;
use Carbon\CarbonImmutable;

final readonly class ResolveEventEscalationsAction
{
    public function handle(string $eventId): void
    {
        EventEscalation::query()
            ->where('event_id', $eventId)
            ->whereNull('resolved_at')
            ->update(['resolved_at' => CarbonImmutable::now()]);
    }
}
