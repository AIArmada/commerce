<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Subscriptions\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Engagement\Features\Subscriptions\Models\Subscription;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class SubscriptionPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Subscription::class, 'viewAny') && OwnerUiScope::canCreate(Subscription::class);
    }

    public function view(Authorizable $user, Subscription $subscription): bool
    {
        return $this->hasModelPermission($user, Subscription::class, 'view') && OwnerUiScope::canAccessRecord($subscription, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, Subscription $subscription): bool
    {
        return $this->hasModelPermission($user, Subscription::class, 'update') && OwnerUiScope::canMutateRecord($subscription);
    }

    public function delete(Authorizable $user, Subscription $subscription): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
