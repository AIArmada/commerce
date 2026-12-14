<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Support;

use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramParticipationGrant;
use Closure;
use LogicException;

final class ProgramParticipationContext
{
    private ?AffiliateProgramParticipationGrant $grant = null;

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    public function within(AffiliateProgramParticipationGrant $grant, Closure $operation): mixed
    {
        if ($this->grant !== null || $grant->getConnection()->transactionLevel() === 0) {
            throw new LogicException('Delegated program participation requires a non-nested active transaction.');
        }

        $this->grant = $grant;

        try {
            return $operation();
        } finally {
            $this->grant = null;
        }
    }

    public function allows(AffiliateProgramMembership $membership): bool
    {
        return $this->grant !== null
            && $this->grant->program_id === $membership->program_id
            && $this->grant->affiliate_id === $membership->affiliate_id
            && ($membership->exists || $membership->participation_grant_id === $this->grant->id)
            && $this->grant->getConnection() === $membership->getConnection()
            && $membership->getConnection()->transactionLevel() > 0;
    }
}
