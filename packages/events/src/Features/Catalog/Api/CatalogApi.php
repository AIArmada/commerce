<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Api;

interface CatalogApi
{
    public function resolveScope(string $scopeType, string $scopeId): ?EventScopeRef;

    public function describeScope(string $scopeType, string $scopeId): ?EventScopeData;

    public function eventExists(string $eventId): bool;

    public function occurrenceBelongsToEvent(string $occurrenceId, string $eventId): bool;

    public function sessionBelongsToOccurrence(string $sessionId, string $occurrenceId): bool;

    /**
     * @return array<string, mixed>
     */
    public function eventMetadata(string $eventId): array;

    public function eventOwnerRef(string $eventId): ?EventOwnerRef;

    public function lockEvent(string $eventId): void;

    /**
     * @param  list<string>  $eventIds
     * @return array<string, string>
     */
    public function lockEventStatuses(array $eventIds, int $connectionIdentity): array;

    public function authorizeManageAdmissions(mixed $actor, string $eventId): void;

    public function createEventFromSubmission(EventCreationData $data): string;

    public function eventModelClass(): string;

    public function occurrenceModelClass(): string;

    public function sessionModelClass(): string;

    public function eventTemplateModelClass(): string;

    /**
     * @return array<string, string>
     */
    public function occurrenceStatusOptions(): array;

    public function eventCanTransitionTo(string $eventId, string $targetState): bool;

    public function occurrenceCanTransitionTo(string $occurrenceId, string $targetState): bool;

    public function sessionCanTransitionTo(string $sessionId, string $targetState): bool;

    public function actorCanManageAdmissions(mixed $actor, string $eventId): bool;

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveEvent(?string $eventId, array $data, mixed $actor): string;

    public function deleteEvent(string $eventId, mixed $actor): bool;

    /**
     * @param  array<string, mixed>  $data
     */
    public function createEventOccurrence(string $eventId, array $data): string;

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateEventOccurrence(string $occurrenceId, array $data): string;

    /**
     * @param  array<string, mixed>  $data
     */
    public function createEventSession(string $occurrenceId, array $data): string;

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateEventSession(string $sessionId, array $data): string;

    public function archiveScheduleRecord(string $scope, string $recordId, mixed $actor): void;

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveEventTemplate(?string $templateId, array $data, mixed $actor): string;

    /**
     * @param  array<string, mixed>  $data
     */
    public function importEventSession(array $data, mixed $actor): string;
}
