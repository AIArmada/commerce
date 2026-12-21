<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Engagement\Features\Interactions\Models\Reaction;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class ReactionPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Reaction::class, 'viewAny') && OwnerUiScope::canCreate(Reaction::class);
    }

    public function view(Authorizable $user, Reaction $reaction): bool
    {
        return $this->hasModelPermission($user, Reaction::class, 'view') && OwnerUiScope::canAccessRecord($reaction, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, Reaction $reaction): bool
    {
        return $this->hasModelPermission($user, Reaction::class, 'update') && OwnerUiScope::canMutateRecord($reaction);
    }

    public function delete(Authorizable $user, Reaction $reaction): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
