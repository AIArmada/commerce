<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Api;

use AIArmada\Ticketing\Data\PassIssuanceContext;

interface PassesApi
{
    /** @return class-string */
    public function passModelClass(): string;

    /** @return class-string */
    public function passHolderModelClass(): string;

    /** @return class-string */
    public function passTransferModelClass(): string;

    /** @return list<string> */
    public function checkInPassIds(string $registrationType, string $registrationClass, string $search = ''): array;

    public function detachPassesFromTicketType(string $ticketTypeId, ?string $ownerType, string | int | null $ownerId): void;

    /** @return list<string> */
    public function issuePasses(PassIssuanceContext $context): array;

    public function revokePassesForRegistration(string $registrationType, string $registrationId, ?string $reason = null): int;

    /** @param list<string> $passIds */
    public function revokePassesByIds(array $passIds, string $reason): int;

    public function countPassesForRegistrationTicket(string $registrationType, string $registrationId, string $ticketTypeId): int;

    public function deletePassesForRegistration(string $registrationType, string $registrationId): void;

    public function deletePassesForTicketable(string $ticketableType, string $ticketableId): void;

    public function isPassValid(string $passId): bool;

    public function passScopeData(string $passId): ?PassScopeData;

    public function lockPassForSeating(string $passId): ?PassSeatingData;
}
