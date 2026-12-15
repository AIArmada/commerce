<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Support;

use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramParticipationGrant;
use AIArmada\Affiliates\Features\Programs\Queries\ProgramParticipationQuery;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

final class ProgramParticipationContext
{
    private ?AffiliateProgramParticipationGrant $grant = null;

    private ?string $membershipId = null;

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    public function within(AffiliateProgramParticipationGrant $grant, Closure $operation, ?AffiliateProgramMembership $membership = null): mixed
    {
        if ($this->grant !== null || $grant->getConnection()->transactionLevel() === 0) {
            throw new LogicException('Delegated program participation requires a non-nested active transaction.');
        }

        if (! $grant->exists || $grant->revoked_at !== null || ($grant->expires_at !== null && ! $grant->expires_at->isFuture())) {
            throw new AuthorizationException('Delegated program participation requires an active persisted grant.');
        }

        if ($membership !== null) {
            app(ProgramParticipationQuery::class)->assertMembershipOrigin($membership, $grant);
            $this->membershipId = $membership->id;
        }

        $this->grant = $grant;

        try {
            return $operation();
        } finally {
            $this->grant = null;
            $this->membershipId = null;
        }
    }

    public function allows(AffiliateProgramMembership $membership): bool
    {
        return $this->grant !== null
            && $this->grant->program_id === $membership->program_id
            && $this->grant->affiliate_id === $membership->affiliate_id
            && ($membership->exists ? $membership->id === $this->membershipId : $membership->participation_grant_id === $this->grant->id)
            && $this->grant->getConnection() === $membership->getConnection()
            && $membership->getConnection()->transactionLevel() > 0;
    }
}
