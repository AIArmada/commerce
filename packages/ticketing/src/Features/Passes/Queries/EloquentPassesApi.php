<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Queries;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Ticketing\Data\PassIssuanceContext;
use AIArmada\Ticketing\Features\Passes\Actions\DeletePass;
use AIArmada\Ticketing\Features\Passes\Actions\IssuePassesAction;
use AIArmada\Ticketing\Features\Passes\Actions\RevokePassAction;
use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
use AIArmada\Ticketing\Features\Passes\Api\PassScopeData;
use AIArmada\Ticketing\Features\Passes\Api\PassSeatingData;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use AIArmada\Ticketing\Features\Passes\Models\PassTransfer;
use AIArmada\Ticketing\Features\Passes\Persistence\PassDetacher;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use AIArmada\Ticketing\States\Activated;
use AIArmada\Ticketing\States\Issued;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentPassesApi implements PassesApi
{
    public function __construct(
        private PassDetacher $detacher,
        private IssuePassesAction $issuePasses,
        private RevokePassAction $revokePass,
        private DeletePass $deletePass,
        private TicketTypeApi $ticketTypes,
    ) {}

    /** @return class-string<Model> */
    public function passModelClass(): string
    {
        return Pass::class;
    }

    /** @return class-string<Model> */
    public function passHolderModelClass(): string
    {
        return PassHolder::class;
    }

    /** @return class-string<Model> */
    public function passTransferModelClass(): string
    {
        return PassTransfer::class;
    }

    public function checkInPassIds(string $registrationType, string $registrationClass, string $search = ''): array
    {
        $query = Pass::query()
            ->where('registration_type', $registrationType)
            ->whereHasMorph(
                'registration',
                [$registrationClass],
                fn (Builder $registrationQuery): Builder => $registrationQuery
                    ->whereHas('event', fn (Builder $eventQuery): Builder => OwnerUiScope::apply($eventQuery, includeGlobal: false)),
            );

        if ($search !== '') {
            $pattern = LikeSearch::contains($search);

            $query->where(function (Builder $q) use ($pattern, $registrationClass): void {
                LikeSearch::whereLike($q, 'pass_no', $pattern);
                $q->orWhereHasMorph(
                    'registration',
                    [$registrationClass],
                    fn (Builder $r) => LikeSearch::whereLike($r, 'registration_no', $pattern),
                );
            });
        }

        $ids = [];

        foreach ($query->latest()->get() as $pass) {
            $ids[] = (string) $pass->getKey();
        }

        return $ids;
    }

    public function detachPassesFromTicketType(string $ticketTypeId, ?string $ownerType, string | int | null $ownerId): void
    {
        $this->detacher->detachFromTicketType($ticketTypeId, $ownerType, $ownerId);
    }

    public function issuePasses(PassIssuanceContext $context): array
    {
        $ticketTypeClass = ModelClassGuard::assertModelClass($this->ticketTypes->ticketTypeModelClass());
        $ticketType = $ticketTypeClass::query()->findOrFail($context->ticketTypeId);

        $passes = $this->issuePasses->handle(new PassIssuanceContext(
            ticketTypeId: (string) $ticketType->getKey(),
            quantity: $context->quantity,
            holderAttributes: $context->holderAttributes,
            metadata: $context->metadata,
            registrationType: $context->registrationType,
            registrationId: $context->registrationId,
            occurrenceId: $context->occurrenceId,
            sessionId: $context->sessionId,
            issuedAt: $context->issuedAt,
        ));

        return array_values($passes
            ->map(static fn (Pass $pass): string => (string) $pass->getKey())
            ->all());
    }

    public function revokePassesForRegistration(string $registrationType, string $registrationId, ?string $reason = null): int
    {
        $passes = Pass::query()
            ->where('registration_type', $registrationType)
            ->where('registration_id', $registrationId)
            ->get();

        $revoked = 0;

        foreach ($passes as $pass) {
            if ($pass->status instanceof Issued || $pass->status instanceof Activated) {
                $this->revokePass->handle($pass, $reason ?? 'Registration terminal');
                $revoked++;
            }
        }

        return $revoked;
    }

    public function revokePassesByIds(array $passIds, string $reason): int
    {
        if ($passIds === []) {
            return 0;
        }

        $passes = Pass::query()->whereKey($passIds)->get();
        $revoked = 0;

        foreach ($passes as $pass) {
            if (! ($pass->status instanceof Issued || $pass->status instanceof Activated)) {
                continue;
            }

            $this->revokePass->handle($pass, $reason);
            $revoked++;
        }

        return $revoked;
    }

    public function countPassesForRegistrationTicket(string $registrationType, string $registrationId, string $ticketTypeId): int
    {
        return Pass::query()
            ->where('registration_type', $registrationType)
            ->where('registration_id', $registrationId)
            ->where('ticket_type_id', $ticketTypeId)
            ->count();
    }

    public function deletePassesForRegistration(string $registrationType, string $registrationId): void
    {
        Pass::query()
            ->where('registration_type', $registrationType)
            ->where('registration_id', $registrationId)
            ->chunkById(200, function (iterable $passes): void {
                foreach ($passes as $pass) {
                    $this->deletePass->handle($pass);
                }
            });
    }

    public function deletePassesForTicketable(string $ticketableType, string $ticketableId): void
    {
        Pass::query()
            ->where('ticketable_type', $ticketableType)
            ->where('ticketable_id', $ticketableId)
            ->chunkById(200, function (iterable $passes): void {
                foreach ($passes as $pass) {
                    $this->deletePass->handle($pass);
                }
            });
    }

    public function isPassValid(string $passId): bool
    {
        $pass = Pass::query()->find($passId);

        return $pass instanceof Pass && $pass->isValid();
    }

    public function passScopeData(string $passId): ?PassScopeData
    {
        $pass = Pass::query()->with('ticketable')->find($passId);

        if (! $pass instanceof Pass) {
            return null;
        }

        $ticketable = $pass->ticketable;

        return new PassScopeData(
            id: (string) $pass->getKey(),
            registrationType: $pass->registration_type !== null ? (string) $pass->registration_type : null,
            registrationId: $pass->registration_id !== null ? (string) $pass->registration_id : null,
            sessionId: $pass->session_id !== null ? (string) $pass->session_id : null,
            occurrenceId: $pass->occurrence_id !== null ? (string) $pass->occurrence_id : null,
            ticketableType: $ticketable instanceof Model ? $ticketable->getMorphClass() : null,
            ticketableId: $ticketable instanceof Model ? (string) $ticketable->getKey() : null,
        );
    }

    public function lockPassForSeating(string $passId): ?PassSeatingData
    {
        $pass = Pass::query()->whereKey($passId)->lockForUpdate()->first();

        if (! $pass instanceof Pass || ! ($pass->status instanceof Issued || $pass->status instanceof Activated) || ! $pass->isValid()) {
            return null;
        }

        if ($pass->seatAllocations()->withoutGlobalScope(OwnerScope::class)->where('status', 'active')->exists()) {
            return null;
        }

        $pass->load('ticketType.ticketable');
        $ticketType = $pass->getRelationValue('ticketType');
        $ticketable = $pass->ticketable;
        $seatingMode = $ticketType instanceof Model ? $ticketType->getAttribute('seating_mode') : null;

        return new PassSeatingData(
            id: (string) $pass->getKey(),
            morphType: $pass->getMorphClass(),
            passNo: $pass->pass_no !== null ? (string) $pass->pass_no : null,
            connectionName: $pass->getConnection()->getName(),
            sessionId: $pass->session_id !== null ? (string) $pass->session_id : null,
            occurrenceId: $pass->occurrence_id !== null ? (string) $pass->occurrence_id : null,
            ticketableType: $ticketable instanceof Model ? $ticketable->getMorphClass() : null,
            ticketableId: $ticketable instanceof Model ? (string) $ticketable->getKey() : null,
            ticketTypeId: $pass->ticket_type_id !== null ? (string) $pass->ticket_type_id : null,
            seatingMode: $seatingMode instanceof SeatingMode ? $seatingMode : null,
        );
    }
}
