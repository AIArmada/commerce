<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Queries;

use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Events\Features\Catalog\Actions\ArchiveScheduleRecordAction;
use AIArmada\Events\Features\Catalog\Actions\CreateEventFromSubmissionAction;
use AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction;
use AIArmada\Events\Features\Catalog\Actions\ImportEventSessionAction;
use AIArmada\Events\Features\Catalog\Actions\ManageEventAction;
use AIArmada\Events\Features\Catalog\Actions\ManageEventTemplateAction;
use AIArmada\Events\Features\Catalog\Actions\UpdateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Actions\UpdateEventSessionAction;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Catalog\Api\EventCreationData;
use AIArmada\Events\Features\Catalog\Api\EventOwnerRef;
use AIArmada\Events\Features\Catalog\Api\EventScopeData;
use AIArmada\Events\Features\Catalog\Api\EventScopeRef;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Catalog\Models\EventTemplate;
use AIArmada\Events\Features\Catalog\States\EventStatus\Archived as EventArchived;
use AIArmada\Events\Features\Catalog\States\EventStatus\Cancelled as EventCancelled;
use AIArmada\Events\Features\Catalog\States\EventStatus\Completed as EventCompleted;
use AIArmada\Events\Features\Catalog\States\EventStatus\Delayed as EventDelayed;
use AIArmada\Events\Features\Catalog\States\EventStatus\Draft as EventDraft;
use AIArmada\Events\Features\Catalog\States\EventStatus\Expired as EventExpired;
use AIArmada\Events\Features\Catalog\States\EventStatus\PendingReview as EventPendingReview;
use AIArmada\Events\Features\Catalog\States\EventStatus\Postponed as EventPostponed;
use AIArmada\Events\Features\Catalog\States\EventStatus\Published as EventPublished;
use AIArmada\Events\Features\Catalog\States\EventStatus\Rescheduled as EventRescheduled;
use AIArmada\Events\Features\Catalog\States\EventStatus\Scheduled as EventScheduled;
use AIArmada\Events\Features\Catalog\States\EventStatus\Voided as EventVoided;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Archived as OccurrenceArchived;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Cancelled as OccurrenceCancelled;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Completed as OccurrenceCompleted;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Delayed as OccurrenceDelayed;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Draft as OccurrenceDraft;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Live as OccurrenceLive;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\OccurrenceStatus;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Postponed as OccurrencePostponed;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Published as OccurrencePublished;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Rescheduled as OccurrenceRescheduled;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Scheduled as OccurrenceScheduled;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use LogicException;
use RuntimeException;

final class EloquentCatalogApi implements CatalogApi
{
    public function __construct(
        private readonly CreateEventFromSubmissionAction $createEventFromSubmission,
        private readonly ManageEventAction $manageEvent,
        private readonly CreateEventOccurrenceAction $createOccurrence,
        private readonly UpdateEventOccurrenceAction $updateOccurrence,
        private readonly CreateEventSessionAction $createSession,
        private readonly UpdateEventSessionAction $updateSession,
        private readonly ArchiveScheduleRecordAction $archiveScheduleRecord,
        private readonly ManageEventTemplateAction $manageTemplate,
        private readonly ImportEventSessionAction $importSession,
    ) {}

    public function resolveScope(string $scopeType, string $scopeId): ?EventScopeRef
    {
        if ($scopeType === 'event') {
            return $this->eventExists($scopeId)
                ? new EventScopeRef(eventId: $scopeId)
                : null;
        }

        if ($scopeType === 'occurrence') {
            $occurrenceClass = ModelResolver::occurrenceClass();
            $occurrence = $occurrenceClass::query()->whereKey($scopeId)->first();

            if (! $occurrence instanceof EventOccurrence) {
                return null;
            }

            return new EventScopeRef(
                eventId: (string) $occurrence->event_id,
                occurrenceId: $scopeId,
            );
        }

        if ($scopeType === 'session') {
            $sessionClass = ModelResolver::sessionClass();
            $session = $sessionClass::query()->whereKey($scopeId)->first();

            if (! $session instanceof EventSession) {
                return null;
            }

            return new EventScopeRef(
                eventId: (string) $session->event_id,
                occurrenceId: $session->event_occurrence_id !== null ? (string) $session->event_occurrence_id : null,
                sessionId: $scopeId,
            );
        }

        return null;
    }

    public function describeScope(string $scopeType, string $scopeId): ?EventScopeData
    {
        return match ($scopeType) {
            'event' => $this->describeEvent($scopeId),
            'occurrence' => $this->describeOccurrence($scopeId),
            'session' => $this->describeSession($scopeId),
            default => null,
        };
    }

    public function eventExists(string $eventId): bool
    {
        $eventClass = ModelResolver::eventClass();

        return $eventClass::query()->whereKey($eventId)->exists();
    }

    public function occurrenceBelongsToEvent(string $occurrenceId, string $eventId): bool
    {
        $occurrenceClass = ModelResolver::occurrenceClass();

        return $occurrenceClass::query()
            ->whereKey($occurrenceId)
            ->where('event_id', $eventId)
            ->exists();
    }

    public function sessionBelongsToOccurrence(string $sessionId, string $occurrenceId): bool
    {
        $sessionClass = ModelResolver::sessionClass();

        return $sessionClass::query()
            ->whereKey($sessionId)
            ->where('event_occurrence_id', $occurrenceId)
            ->exists();
    }

    public function eventMetadata(string $eventId): array
    {
        $eventClass = ModelResolver::eventClass();
        $event = $eventClass::query()->whereKey($eventId)->first();

        if (! $event instanceof Event) {
            return [];
        }

        $metadata = $event->metadata;

        return is_array($metadata) ? $metadata : [];
    }

    public function eventOwnerRef(string $eventId): ?EventOwnerRef
    {
        $eventClass = ModelResolver::eventClass();
        $event = $eventClass::query()->whereKey($eventId)->first();

        if (! $event instanceof Event) {
            return null;
        }

        $ownerType = $event->getAttribute('owner_type');
        $ownerId = $event->getAttribute('owner_id');

        if (! is_string($ownerType) || $ownerType === '' || $ownerId === null || $ownerId === '') {
            return null;
        }

        return new EventOwnerRef(type: $ownerType, id: (string) $ownerId);
    }

    public function lockEvent(string $eventId): void
    {
        $eventClass = ModelResolver::eventClass();
        $eventClass::query()->whereKey($eventId)->lockForUpdate()->firstOrFail();
    }

    public function lockEventStatuses(array $eventIds, int $connectionIdentity): array
    {
        if ($eventIds === []) {
            return [];
        }

        $eventClass = ModelResolver::eventClass();
        $connection = (new $eventClass)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() < 1) {
            throw new RuntimeException('Event status locks require the caller transaction on a shared connection.');
        }

        return OwnerScopeOverride::withoutIncludeGlobal(function () use ($eventClass, $eventIds): array {
            $statuses = [];

            foreach ($eventClass::query()->whereKey(array_values(array_unique($eventIds)))->orderBy('id')->lockForUpdate()->get(['id', 'status']) as $event) {
                if ($event instanceof Event) {
                    $statuses[(string) $event->getKey()] = $event->status->getValue();
                }
            }

            return $statuses;
        });
    }

    public function authorizeManageAdmissions(mixed $actor, string $eventId): void
    {
        $eventClass = ModelResolver::eventClass();
        $event = $eventClass::query()->whereKey($eventId)->firstOrFail();

        Gate::forUser($actor)->authorize('manageAdmissions', $event);
    }

    public function createEventFromSubmission(EventCreationData $data): string
    {
        return $this->createEventFromSubmission->handle($data);
    }

    public function eventModelClass(): string
    {
        return ModelResolver::eventClass();
    }

    public function occurrenceModelClass(): string
    {
        return ModelResolver::occurrenceClass();
    }

    public function sessionModelClass(): string
    {
        return ModelResolver::sessionClass();
    }

    public function eventTemplateModelClass(): string
    {
        return EventTemplate::class;
    }

    public function occurrenceStatusOptions(): array
    {
        return OccurrenceStatus::options();
    }

    public function eventCanTransitionTo(string $eventId, string $targetState): bool
    {
        $stateClass = match ($targetState) {
            'draft' => EventDraft::class,
            'pending_review' => EventPendingReview::class,
            'scheduled' => EventScheduled::class,
            'published' => EventPublished::class,
            'delayed' => EventDelayed::class,
            'postponed' => EventPostponed::class,
            'rescheduled' => EventRescheduled::class,
            'cancelled' => EventCancelled::class,
            'completed' => EventCompleted::class,
            'archived' => EventArchived::class,
            'voided' => EventVoided::class,
            'expired' => EventExpired::class,
            default => null,
        };

        if ($stateClass === null) {
            return false;
        }

        $eventClass = ModelResolver::eventClass();
        $event = $eventClass::query()->whereKey($eventId)->first();

        return $event instanceof Event && $event->status->canTransitionTo($stateClass);
    }

    public function occurrenceCanTransitionTo(string $occurrenceId, string $targetState): bool
    {
        $occurrenceClass = ModelResolver::occurrenceClass();
        $occurrence = $occurrenceClass::query()->whereKey($occurrenceId)->first();

        return $occurrence instanceof EventOccurrence && $this->occurrenceStateCanTransition($occurrence, $targetState);
    }

    public function sessionCanTransitionTo(string $sessionId, string $targetState): bool
    {
        $sessionClass = ModelResolver::sessionClass();
        $session = $sessionClass::query()->whereKey($sessionId)->first();

        return $session instanceof EventSession && $this->occurrenceStateCanTransition($session, $targetState);
    }

    public function actorCanManageAdmissions(mixed $actor, string $eventId): bool
    {
        if (! $actor instanceof Authenticatable) {
            return false;
        }

        $eventClass = ModelResolver::eventClass();
        $event = $eventClass::query()->whereKey($eventId)->first();

        return $event instanceof Event && Gate::forUser($actor)->allows('manageAdmissions', $event);
    }

    public function saveEvent(?string $eventId, array $data, mixed $actor): string
    {
        return (string) $this->manageEvent->save($eventId, $data, $actor)->getKey();
    }

    public function deleteEvent(string $eventId, mixed $actor): bool
    {
        return $this->manageEvent->delete($eventId, $actor);
    }

    public function createEventOccurrence(string $eventId, array $data): string
    {
        $event = EventWriteGuard::findOrFail($eventId);

        if (! $event instanceof Event) {
            throw new LogicException('Configured event model must extend Event.');
        }

        return (string) $this->createOccurrence->handle($event, $data)->getKey();
    }

    public function updateEventOccurrence(string $occurrenceId, array $data): string
    {
        $occurrenceClass = ModelResolver::occurrenceClass();
        $occurrence = $occurrenceClass::query()->whereKey($occurrenceId)->firstOrFail();

        if (! $occurrence instanceof EventOccurrence) {
            throw new LogicException('Configured occurrence model must extend EventOccurrence.');
        }

        return (string) $this->updateOccurrence->handle($occurrence, $data)['occurrence']->getKey();
    }

    public function createEventSession(string $occurrenceId, array $data): string
    {
        $occurrenceClass = ModelResolver::occurrenceClass();
        $occurrence = $occurrenceClass::query()->whereKey($occurrenceId)->firstOrFail();

        if (! $occurrence instanceof EventOccurrence) {
            throw new LogicException('Configured occurrence model must extend EventOccurrence.');
        }

        return (string) $this->createSession->handle($occurrence, $data)->getKey();
    }

    public function updateEventSession(string $sessionId, array $data): string
    {
        $sessionClass = ModelResolver::sessionClass();
        $session = $sessionClass::query()->whereKey($sessionId)->firstOrFail();

        if (! $session instanceof EventSession) {
            throw new LogicException('Configured session model must extend EventSession.');
        }

        return (string) $this->updateSession->handle($session, $data)['session']->getKey();
    }

    public function archiveScheduleRecord(string $scope, string $recordId, mixed $actor): void
    {
        $this->archiveScheduleRecord->handle($scope, $recordId, $actor);
    }

    public function saveEventTemplate(?string $templateId, array $data, mixed $actor): string
    {
        return (string) $this->manageTemplate->save($templateId, $data, $actor)->getKey();
    }

    public function importEventSession(array $data, mixed $actor): string
    {
        return (string) $this->importSession->handle($data, $actor)->getKey();
    }

    private function occurrenceStateCanTransition(EventOccurrence | EventSession $record, string $targetState): bool
    {
        $stateClass = match ($targetState) {
            'draft' => OccurrenceDraft::class,
            'scheduled' => OccurrenceScheduled::class,
            'published' => OccurrencePublished::class,
            'live' => OccurrenceLive::class,
            'delayed' => OccurrenceDelayed::class,
            'postponed' => OccurrencePostponed::class,
            'rescheduled' => OccurrenceRescheduled::class,
            'cancelled' => OccurrenceCancelled::class,
            'completed' => OccurrenceCompleted::class,
            'archived' => OccurrenceArchived::class,
            default => null,
        };

        return $stateClass !== null && $record->status->canTransitionTo($stateClass);
    }

    private function describeEvent(string $eventId): ?EventScopeData
    {
        $eventClass = ModelResolver::eventClass();
        $event = $eventClass::query()->whereKey($eventId)->first();

        if (! $event instanceof Event) {
            return null;
        }

        $startsAt = $this->toImmutable($event->primaryOccurrence()->first(['starts_at'])?->starts_at);

        return new EventScopeData(
            scopeType: 'event',
            scopeId: (string) $event->getKey(),
            eventId: (string) $event->getKey(),
            occurrenceId: null,
            sessionId: null,
            morphClass: $event->getMorphClass(),
            title: $event->title,
            status: $event->status->getValue(),
            capacity: null,
            startsAt: $startsAt,
            pricingMode: $event->effectivePricingMode()->value,
            registrationMode: $event->effectiveRegistrationMode()->value,
            shouldIssuePassesForFree: $event->shouldIssuePassesForFree(),
        );
    }

    private function describeOccurrence(string $occurrenceId): ?EventScopeData
    {
        $occurrenceClass = ModelResolver::occurrenceClass();
        $occurrence = $occurrenceClass::query()->whereKey($occurrenceId)->first();

        if (! $occurrence instanceof EventOccurrence) {
            return null;
        }

        return new EventScopeData(
            scopeType: 'occurrence',
            scopeId: (string) $occurrence->getKey(),
            eventId: (string) $occurrence->event_id,
            occurrenceId: (string) $occurrence->getKey(),
            sessionId: null,
            morphClass: $occurrence->getMorphClass(),
            title: $occurrence->title,
            status: $occurrence->status->getValue(),
            capacity: $occurrence->capacity,
            startsAt: $this->toImmutable($occurrence->starts_at),
            pricingMode: $occurrence->effectivePricingMode()->value,
            registrationMode: $occurrence->effectiveRegistrationMode()->value,
            shouldIssuePassesForFree: $occurrence->shouldIssuePassesForFree(),
        );
    }

    private function describeSession(string $sessionId): ?EventScopeData
    {
        $sessionClass = ModelResolver::sessionClass();
        $session = $sessionClass::query()->whereKey($sessionId)->first();

        if (! $session instanceof EventSession) {
            return null;
        }

        return new EventScopeData(
            scopeType: 'session',
            scopeId: (string) $session->getKey(),
            eventId: (string) $session->event_id,
            occurrenceId: $session->event_occurrence_id !== null ? (string) $session->event_occurrence_id : null,
            sessionId: (string) $session->getKey(),
            morphClass: $session->getMorphClass(),
            title: $session->title,
            status: $session->status->getValue(),
            capacity: $session->capacity,
            startsAt: $this->toImmutable($session->starts_at),
            pricingMode: $session->effectivePricingMode()->value,
            registrationMode: $session->effectiveRegistrationMode()->value,
            shouldIssuePassesForFree: $session->shouldIssuePassesForFree(),
        );
    }

    private function toImmutable(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof CarbonImmutable) {
            return $value;
        }

        if ($value instanceof CarbonInterface || $value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        return null;
    }
}
