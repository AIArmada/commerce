<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Policies;

use AIArmada\CommerceSupport\Policies\EnforcesOwnerScope;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;

final class CommunicationDeliveryPolicy
{
    use EnforcesOwnerScope;

    public function viewAny(mixed $user): bool
    {
        return $user !== null && $this->ownerContextAllowsAccess(CommunicationDelivery::class);
    }

    public function view(mixed $user, CommunicationDelivery $record): bool
    {
        return $user !== null && $this->isViewableInOwnerScope($record);
    }

    public function create(mixed $user): bool
    {
        return false;
    }

    public function update(mixed $user, CommunicationDelivery $record): bool
    {
        return false;
    }

    public function delete(mixed $user, CommunicationDelivery $record): bool
    {
        return false;
    }

    public function deleteAny(mixed $user): bool
    {
        return false;
    }
}
