<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Actions;

use AIArmada\Events\Contracts\EventScopeCascadeDeleter;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceDeletion;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationAnswer;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationItem;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationParticipant;
use AIArmada\Events\Features\Registrations\Queries\RegistrationDeletionTree;
use AIArmada\Events\Features\Registrations\Support\RegistrationDeletionBatch;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ExtensionRegistry;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final readonly class DeleteRegistrationDependents
{
    public function __construct(
        private ExtensionRegistry $extensions,
        private RegistrationDeletionTree $tree,
        private RegistrationDeletionBatch $batch,
        private ParticipantAttendanceDeletion $attendance,
    ) {}

    public function deleteRegistration(EventRegistration $registration): ?bool
    {
        return $registration->delete();
    }

    public function handle(EventRegistration $registration): void
    {
        $connection = $registration->getConnection();
        $class = ModelResolver::registrationClass();
        $eventId = $registration->event_id;
        $id = (string) $registration->getKey();

        if ($connection->transactionLevel() === 0 || (new $class)->getConnection() !== $connection) {
            throw new LogicException('Registration deletion requires a shared database transaction.');
        }

        $event = EventWriteGuard::findOrFail($eventId, lockForUpdate: true);

        if ($event->getConnection() !== $connection) {
            throw new LogicException('Event and registrations must share a database connection.');
        }

        $locked = $class::query()->whereKey($id)->lockForUpdate()->firstOrFail();

        if (! $locked instanceof EventRegistration || $locked->event_id !== $eventId) {
            throw new LogicException('Registration event changed before deletion.');
        }

        if (! $this->batch->contains($id)) {
            $ordered = $this->tree->forEvent($eventId, [$id]);
            $this->deleteOrdered(array_values(array_filter($ordered, static fn (string $child): bool => $child !== $id)));
        }

        foreach ($locked->participants()->lazyById(200) as $participant) {
            if (EventRegistrationAnswer::query()
                ->withoutGlobalScope(EventWriteGuard::OWNER_SCOPE)
                ->where('event_registration_participant_id', $participant->getKey())
                ->where('event_registration_id', '!=', $id)->exists()) {
                throw new LogicException('A participant answer belongs to a different registration.');
            }

            foreach ($participant->answers()->lazyById(200) as $answer) {
                $this->deleteDependent($answer);
            }

            $this->attendance->deleteForParticipant($eventId, $id, (string) $participant->getKey());
            $this->deleteDependent($participant);
        }

        foreach ($locked->answers()->lazyById(200) as $answer) {
            $this->deleteDependent($answer);
        }

        foreach ($locked->items()->lazyById(200) as $item) {
            $this->deleteDependent($item);
        }

        foreach ($this->extensions->resolve('events.cascade-delete', EventScopeCascadeDeleter::class) as $deleter) {
            $deleter->deleteForScope('registration', $id, $locked->getMorphClass());
        }
    }

    /** @param  list<string>|null  $roots */
    public function deleteTree(string $eventId, ?array $roots = null): void
    {
        $class = ModelResolver::registrationClass();
        $connection = (new $class)->getConnection();

        $connection->transaction(function () use ($eventId, $roots, $connection): void {
            $event = EventWriteGuard::findOrFail($eventId, lockForUpdate: true);

            if ($event->getConnection() !== $connection) {
                throw new LogicException('Event and registrations must share a database connection.');
            }

            $this->deleteOrdered($this->tree->forEvent($eventId, $roots));
        });
    }

    /** @param  list<string>  $ordered */
    private function deleteOrdered(array $ordered): void
    {
        $class = ModelResolver::registrationClass();

        $this->batch->run($ordered, function () use ($class, $ordered): void {
            foreach (array_chunk($ordered, 200) as $ids) {
                $rows = $class::query()->whereKey($ids)->get()->keyBy(fn (Model $row): string => (string) $row->getKey());

                foreach ($ids as $id) {
                    $registration = $rows->get($id);

                    if (! $registration instanceof EventRegistration || $registration->delete() !== true) {
                        throw new LogicException('A registration could not be deleted through its configured model.');
                    }
                }
            }
        });
    }

    private function deleteDependent(EventRegistrationAnswer | EventRegistrationItem | EventRegistrationParticipant $model): void
    {
        if ($model->delete() !== true) {
            throw new LogicException('A registration dependent could not be deleted.');
        }
    }
}
