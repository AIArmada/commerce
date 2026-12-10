<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\Events\Events\EventSessionDeleted;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Archived;
use AIArmada\Events\Features\Changes\Api\ChangesWriteApi;
use AIArmada\Events\Platform\EventWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class DeleteEventSessionAction
{
    public function handle(EventSession $session): void
    {
        EventWriteGuard::findOrFail($session->event_id);

        DB::transaction(function () use ($session): void {
            /** @var EventSession $session */
            $session = $session->newQuery()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();
            EventWriteGuard::findOrFail($session->event_id);

            if ($session->status instanceof Archived) {
                return;
            }

            $originalStatus = (string) $session->status->getValue();

            $session->archived_at = CarbonImmutable::now();
            $session->status->transitionTo(Archived::class);

            app(ChangesWriteApi::class)->dispatchChange(
                eventId: (string) $session->event_id,
                changeType: 'archived',
                reason: $session->status_reason,
                occurrenceId: $session->event_occurrence_id,
                sessionId: (string) $session->getKey(),
                oldValue: ['status' => $originalStatus],
                newValue: ['status' => $session->status->getValue()],
            );

            DB::afterCommit(static fn () => event(new EventSessionDeleted(
                (string) $session->getKey(),
                (string) $session->event_id,
            )));
        });
    }
}
