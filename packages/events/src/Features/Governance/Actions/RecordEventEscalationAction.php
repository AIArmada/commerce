<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Governance\Actions;

use AIArmada\Events\Data\EventEscalationType;
use AIArmada\Events\Features\Governance\Models\EventEscalation;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Platform\EventWriteGuard;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final readonly class RecordEventEscalationAction
{
    public function record(Event $event, EventEscalationType $type, string $reason, CarbonImmutable $now): ?EventEscalation
    {
        return DB::transaction(function () use ($event, $type, $reason, $now): ?EventEscalation {
            EventWriteGuard::findOrFail($event, lockForUpdate: true);
            $decisionKey = $event->id.':'.$type->value;

        $created = EventEscalation::query()->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'event_id' => $event->id,
            'type' => $type->value,
            'decision_key' => $decisionKey,
            'reason' => $reason,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($created === 0) {
            return null;
        }

            return EventEscalation::query()->where('decision_key', $decisionKey)->firstOrFail();
        });
    }

    public function markDispatched(EventEscalation $escalation, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($escalation, $now): void {
            EventWriteGuard::findOrFail($escalation->event_id, lockForUpdate: true);
            $current = EventEscalation::query()->whereKey($escalation->getKey())->lockForUpdate()->firstOrFail();
            if ($current->dispatched_at === null && ! $current->update(['dispatched_at' => $now])) {
                throw new \RuntimeException('Escalation dispatch marker was vetoed.');
            }
        });
    }
}
