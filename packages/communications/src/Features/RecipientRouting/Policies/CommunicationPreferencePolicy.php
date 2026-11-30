<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Policies;

use AIArmada\CommerceSupport\Policies\EnforcesOwnerScope;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;

final class CommunicationPreferencePolicy
{
    use EnforcesOwnerScope;

    public function viewAny(mixed $user): bool
    {
        return $user !== null && $this->ownerContextAllowsAccess(CommunicationPreference::class);
    }

    public function view(mixed $user, CommunicationPreference $record): bool
    {
        return $user !== null && $this->isViewableInOwnerScope($record);
    }

    public function create(mixed $user): bool
    {
        return false;
    }

    public function update(mixed $user, CommunicationPreference $record): bool
    {
        return false;
    }

    public function delete(mixed $user, CommunicationPreference $record): bool
    {
        return false;
    }

    public function deleteAny(mixed $user): bool
    {
        return false;
    }
}
