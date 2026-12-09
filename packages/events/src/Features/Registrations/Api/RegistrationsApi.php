<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Api;

interface RegistrationsApi
{
    public function registrationMorphClass(): string;

    public function summarize(string $registrationId): ?RegistrationSummary;

    public function offlineAdmissionForOrder(string $eventId, string $orderId, string $orderType): ?RegistrationSummary;

    /**
     * @param  list<string>|null  $registrationIds
     * @return list<RegistrationSummary>
     */
    public function forOrder(string $orderId, string $orderType, ?array $registrationIds = null): array;

    /**
     * @return list<string>
     */
    public function registrationIdsForOrderItem(
        string $eventId,
        ?string $occurrenceId,
        ?string $sessionId,
        string $orderItemId,
        string $orderItemType,
    ): array;

    /**
     * @return list<string>
     */
    public function registrationIdsWithOrderLink(string $scopeType, string $scopeId): array;

    /**
     * @param  list<string>  $ticketTypeIds
     * @return list<string>
     */
    public function registrationIdsForOrderWithTicketTypes(
        string $orderId,
        string $orderType,
        array $ticketTypeIds,
    ): array;

    /**
     * @return list<EventRegistrationOrderItemRef>
     */
    public function orderItemsForRegistration(string $registrationId): array;

    public function findOrderItem(string $registrationItemId): ?EventRegistrationOrderItemRef;

    /**
     * @param  list<string>  $registrationIds
     * @return list<RegistrationOrderSnapshot>
     */
    public function lockOrderLinks(
        array $registrationIds,
        int $connectionIdentity,
        ?string $orderId = null,
        ?string $orderType = null,
    ): array;

    /**
     * @return list<EventRegistrationParticipantData>
     */
    public function participantsForRegistration(string $registrationId): array;

    public function findParticipant(string $participantId): ?EventRegistrationParticipantData;

    /**
     * @return list<string>
     */
    public function passIdsForRegistration(string $registrationId): array;

    public function lock(string $registrationId): void;

    public function lockScope(string $scopeType, string $scopeId): void;

    public function capacityRemaining(
        string $eventId,
        ?string $occurrenceId,
        ?string $sessionId,
        ?int $capacity,
    ): ?int;

    public function recordPaymentStatus(string $registrationId, string $paymentStatus): void;

    /**
     * @param  array<int, array<string, mixed>>  $participants
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    public function registerForFree(
        string $scopeType,
        string $scopeId,
        array $participants,
        ?string $registrantType = null,
        ?string $registrantId = null,
        array $options = [],
    ): array;

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    public function expandComponents(string $parentRegistrationId, array $options = []): array;

    public function authorizeRefundRequest(mixed $actor, string $registrationId): void;

    public function registrationModelClass(): string;

    public function registrationParticipantModelClass(): string;

    /**
     * @return array<string, string>
     */
    public function registrationStatusOptions(): array;

    public function participantContactValue(string $participantId, string $type): ?string;

    /**
     * @param  array<string, mixed>  $data
     */
    public function importRegistration(array $data, mixed $actor): string;
}
