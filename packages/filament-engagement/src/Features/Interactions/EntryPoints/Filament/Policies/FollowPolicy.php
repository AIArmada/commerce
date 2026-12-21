<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class FollowPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Follow::class, 'viewAny') && OwnerUiScope::canCreate(Follow::class);
    }

    public function view(Authorizable $user, Follow $follow): bool
    {
        return $this->hasModelPermission($user, Follow::class, 'view') && OwnerUiScope::canAccessRecord($follow, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, Follow $follow): bool
    {
        return $this->hasModelPermission($user, Follow::class, 'update') && OwnerUiScope::canMutateRecord($follow);
    }

    public function updateAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Follow::class, 'update') && OwnerUiScope::canCreate(Follow::class);
    }

    public function delete(Authorizable $user, Follow $follow): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
