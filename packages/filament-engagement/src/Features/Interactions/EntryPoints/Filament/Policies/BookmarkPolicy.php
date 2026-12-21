<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class BookmarkPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Bookmark::class, 'viewAny') && OwnerUiScope::canCreate(Bookmark::class);
    }

    public function view(Authorizable $user, Bookmark $bookmark): bool
    {
        return $this->hasModelPermission($user, Bookmark::class, 'view') && OwnerUiScope::canAccessRecord($bookmark, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, Bookmark $bookmark): bool
    {
        return $this->hasModelPermission($user, Bookmark::class, 'update') && OwnerUiScope::canMutateRecord($bookmark);
    }

    public function updateAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Bookmark::class, 'update') && OwnerUiScope::canCreate(Bookmark::class);
    }

    public function delete(Authorizable $user, Bookmark $bookmark): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
