<?php

declare(strict_types=1);

namespace AIArmada\Events\Integrations\Ticketing;

use AIArmada\Events\Contracts\PassPort;
use AIArmada\Events\Data\EventPassIssuanceData;
use AIArmada\Ticketing\Data\PassIssuanceContext;
use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

final class TicketingPassPort implements PassPort
{
    public function __construct(
        private readonly Application $app,
    ) {}

    public function issuePasses(EventPassIssuanceData $issuance): array
    {
        return $this->api()->issuePasses(new PassIssuanceContext(
            ticketTypeId: $issuance->ticketTypeId,
            quantity: max(1, $issuance->quantity),
            holderAttributes: $issuance->holderAttributes,
            metadata: $issuance->metadata,
            registrationType: $issuance->registrationType,
            registrationId: $issuance->registrationId,
            occurrenceId: $issuance->occurrenceId,
            sessionId: $issuance->sessionId,
        ));
    }

    public function revokePasses(string $registrationType, string $registrationId, ?string $reason = null): int
    {
        return $this->api()->revokePassesForRegistration($registrationType, $registrationId, $reason);
    }

    public function revokePassesByIds(array $passIds, string $reason): int
    {
        return $this->api()->revokePassesByIds($passIds, $reason);
    }

    public function countPassesForRegistrationTicket(string $registrationType, string $registrationId, string $ticketTypeId): int
    {
        return $this->api()->countPassesForRegistrationTicket($registrationType, $registrationId, $ticketTypeId);
    }

    public function deletePassesForRegistration(string $registrationType, string $registrationId): void
    {
        $this->api()->deletePassesForRegistration($registrationType, $registrationId);
    }

    public function deletePassesForTicketable(string $ticketableType, string $ticketableId): void
    {
        $this->api()->deletePassesForTicketable($ticketableType, $ticketableId);
    }

    private function api(): PassesApi
    {
        if (! interface_exists(PassesApi::class) || ! $this->app->bound(PassesApi::class)) {
            throw new RuntimeException('The AIArmada ticketing integration is unavailable.');
        }

        return $this->app->make(PassesApi::class);
    }
}
