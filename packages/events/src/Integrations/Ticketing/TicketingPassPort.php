<?php

declare(strict_types=1);

namespace AIArmada\Events\Integrations\Ticketing;

use AIArmada\Events\Contracts\PassPort;
use AIArmada\Events\Data\EventPassIssuanceData;
use AIArmada\Ticketing\Data\PassIssuanceContext;
use AIArmada\Ticketing\Features\Passes\Actions\DeletePass;
use AIArmada\Ticketing\Features\Passes\Actions\IssuePassesAction;
use AIArmada\Ticketing\Features\Passes\Actions\RevokePassAction;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use AIArmada\Ticketing\States\Activated;
use AIArmada\Ticketing\States\Issued;
use RuntimeException;

final class TicketingPassPort implements PassPort
{
    public function issuePasses(EventPassIssuanceData $issuance): array
    {
        $this->ensureAvailable();

        $ticketType = TicketType::query()->findOrFail($issuance->ticketTypeId);

        $passes = app(IssuePassesAction::class)->handle(new PassIssuanceContext(
            ticketTypeId: (string) $ticketType->getKey(),
            quantity: max(1, $issuance->quantity),
            holderAttributes: $issuance->holderAttributes,
            metadata: $issuance->metadata,
            registrationType: $issuance->registrationType,
            registrationId: $issuance->registrationId,
            occurrenceId: $issuance->occurrenceId,
            sessionId: $issuance->sessionId,
        ));

        return array_values($passes
            ->map(static fn (Pass $pass): string => (string) $pass->getKey())
            ->all());
    }

    public function revokePasses(string $registrationType, string $registrationId, ?string $reason = null): int
    {
        $this->ensureAvailable();

        $passes = Pass::query()
            ->where('registration_type', $registrationType)
            ->where('registration_id', $registrationId)
            ->get();

        $revoked = 0;

        foreach ($passes as $pass) {
            if ($pass->status instanceof Issued || $pass->status instanceof Activated) {
                app(RevokePassAction::class)->handle($pass, $reason ?? 'Registration terminal');
                $revoked++;
            }
        }

        return $revoked;
    }

    public function revokePassesByIds(array $passIds, string $reason): int
    {
        $this->ensureAvailable();

        if ($passIds === []) {
            return 0;
        }

        $passes = Pass::query()->whereKey($passIds)->get();
        $revoked = 0;

        foreach ($passes as $pass) {
            if (! ($pass->status instanceof Issued || $pass->status instanceof Activated)) {
                continue;
            }

            app(RevokePassAction::class)->handle($pass, $reason);
            $revoked++;
        }

        return $revoked;
    }

    public function countPassesForRegistrationTicket(string $registrationType, string $registrationId, string $ticketTypeId): int
    {
        $this->ensureAvailable();

        return Pass::query()
            ->where('registration_type', $registrationType)
            ->where('registration_id', $registrationId)
            ->where('ticket_type_id', $ticketTypeId)
            ->count();
    }

    public function deletePassesForRegistration(string $registrationType, string $registrationId): void
    {
        $this->ensureAvailable();

        Pass::query()
            ->where('registration_type', $registrationType)
            ->where('registration_id', $registrationId)
            ->chunkById(200, function (iterable $passes): void {
                foreach ($passes as $pass) {
                    app(DeletePass::class)->handle($pass);
                }
            });
    }

    public function deletePassesForTicketable(string $ticketableType, string $ticketableId): void
    {
        $this->ensureAvailable();

        Pass::query()
            ->where('ticketable_type', $ticketableType)
            ->where('ticketable_id', $ticketableId)
            ->chunkById(200, function (iterable $passes): void {
                foreach ($passes as $pass) {
                    app(DeletePass::class)->handle($pass);
                }
            });
    }

    private function ensureAvailable(): void
    {
        if (! class_exists(Pass::class) || ! class_exists(TicketType::class)) {
            throw new RuntimeException('The AIArmada ticketing integration is unavailable.');
        }
    }
}
