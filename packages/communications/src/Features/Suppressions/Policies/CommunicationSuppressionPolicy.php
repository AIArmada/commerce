<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Suppressions\Policies;

use AIArmada\CommerceSupport\Policies\EnforcesOwnerScope;
use AIArmada\Communications\Features\Suppressions\Models\CommunicationSuppression;

final class CommunicationSuppressionPolicy
{
    use EnforcesOwnerScope;

    public function viewAny(mixed $user): bool
    {
        return $user !== null && $this->ownerContextAllowsAccess(CommunicationSuppression::class);
    }

    public function view(mixed $user, CommunicationSuppression $record): bool
    {
        return $user !== null && $this->isViewableInOwnerScope($record);
    }

    public function create(mixed $user): bool
    {
        return false;
    }

    public function update(mixed $user, CommunicationSuppression $record): bool
    {
        return false;
    }

    public function delete(mixed $user, CommunicationSuppression $record): bool
    {
        return false;
    }

    public function deleteAny(mixed $user): bool
    {
        return false;
    }
}
