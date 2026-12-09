<?php

declare(strict_types=1);

namespace AIArmada\Events\Contracts;

use AIArmada\Events\Data\EventPassIssuanceData;

interface PassPort
{
    /**
     * @return list<string>
     */
    public function issuePasses(EventPassIssuanceData $issuance): array;

    public function revokePasses(string $registrationType, string $registrationId, ?string $reason = null): int;

    /**
     * @param  list<string>  $passIds
     */
    public function revokePassesByIds(array $passIds, string $reason): int;

    public function countPassesForRegistrationTicket(string $registrationType, string $registrationId, string $ticketTypeId): int;

    public function deletePassesForRegistration(string $registrationType, string $registrationId): void;

    public function deletePassesForTicketable(string $ticketableType, string $ticketableId): void;
}
