<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Api;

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
}
