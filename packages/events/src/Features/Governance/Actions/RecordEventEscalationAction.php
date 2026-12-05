<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Governance\Actions;

use AIArmada\Events\Data\EventEscalationType;
use AIArmada\Events\Features\Governance\Models\EventEscalation;
use AIArmada\Events\Platform\EventWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class RecordEventEscalationAction
{
    public function record(Model $event, EventEscalationType $type, string $reason, CarbonImmutable $now): ?EventEscalation
    {
        $connection = $event->getConnection();

        if ($connection !== (new EventEscalation)->getConnection()) {
            throw new InvalidArgumentException('Event and escalation must share a database connection.');
        }

        return $connection->transaction(function () use ($event, $type, $reason, $now): ?EventEscalation {
            $locked = EventWriteGuard::findOrFail($event, lockForUpdate: true);
            $eventId = (string) $locked->getKey();
            $decisionKey = $eventId . ':' . $type->value;

            $created = EventEscalation::query()->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'event_id' => $eventId,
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
        $escalation->getConnection()->transaction(function () use ($escalation, $now): void {
            EventWriteGuard::findOrFail($escalation->event_id, lockForUpdate: true);
            $current = EventEscalation::query()->whereKey($escalation->getKey())->lockForUpdate()->firstOrFail();

            if ($current->dispatched_at === null && ! $current->update(['dispatched_at' => $now])) {
                throw new RuntimeException('Escalation dispatch marker was vetoed.');
            }
        });
    }
}
