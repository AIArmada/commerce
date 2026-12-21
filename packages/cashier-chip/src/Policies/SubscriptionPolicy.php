<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Policies;

use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use Illuminate\Auth\Access\HandlesAuthorization;

final class SubscriptionPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Subscription::class, 'viewAny')
            && OwnerUiScope::canCreate(Subscription::class);
    }

    public function view(mixed $user, Subscription $subscription): bool
    {
        return $this->hasModelPermission($user, Subscription::class, 'view')
            && OwnerUiScope::canAccessRecord($subscription);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, Subscription::class, 'create')
            && OwnerUiScope::canCreate(Subscription::class);
    }

    public function update(mixed $user, Subscription $subscription): bool
    {
        return $this->hasModelPermission($user, Subscription::class, 'update')
            && OwnerUiScope::canMutateRecord($subscription);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Subscription::class, 'update')
            && OwnerUiScope::canCreate(Subscription::class);
    }

    public function delete(mixed $user, Subscription $subscription): bool
    {
        return $this->hasModelPermission($user, Subscription::class, 'delete')
            && OwnerUiScope::canMutateRecord($subscription);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Subscription::class, 'delete')
            && OwnerUiScope::canCreate(Subscription::class);
    }
}
