<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Policies;

use AIArmada\CommerceSupport\Policies\EnforcesOwnerScope;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationBatch;

final class CommunicationBatchPolicy
{
    use EnforcesOwnerScope;

    public function viewAny(mixed $user): bool
    {
        return $user !== null && $this->ownerContextAllowsAccess(CommunicationBatch::class);
    }

    public function view(mixed $user, CommunicationBatch $record): bool
    {
        return $user !== null && $this->isViewableInOwnerScope($record);
    }

    public function create(mixed $user): bool
    {
        return false;
    }

    public function update(mixed $user, CommunicationBatch $record): bool
    {
        return false;
    }

    public function delete(mixed $user, CommunicationBatch $record): bool
    {
        return false;
    }

    public function deleteAny(mixed $user): bool
    {
        return false;
    }
}
