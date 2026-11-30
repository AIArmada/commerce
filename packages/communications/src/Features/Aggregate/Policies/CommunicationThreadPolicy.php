<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Policies;

use AIArmada\CommerceSupport\Policies\EnforcesOwnerScope;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationThread;

final class CommunicationThreadPolicy
{
    use EnforcesOwnerScope;

    public function viewAny(mixed $user): bool
    {
        return $user !== null && $this->ownerContextAllowsAccess(CommunicationThread::class);
    }

    public function view(mixed $user, CommunicationThread $record): bool
    {
        return $user !== null && $this->isViewableInOwnerScope($record);
    }

    public function create(mixed $user): bool
    {
        return false;
    }

    public function update(mixed $user, CommunicationThread $record): bool
    {
        return false;
    }

    public function delete(mixed $user, CommunicationThread $record): bool
    {
        return false;
    }

    public function deleteAny(mixed $user): bool
    {
        return false;
    }
}
