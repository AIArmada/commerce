<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollection;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class BookmarkCollectionPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, BookmarkCollection::class, 'viewAny') && OwnerUiScope::canCreate(BookmarkCollection::class);
    }

    public function view(Authorizable $user, BookmarkCollection $bookmarkCollection): bool
    {
        return $this->hasModelPermission($user, BookmarkCollection::class, 'view') && OwnerUiScope::canAccessRecord($bookmarkCollection, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, BookmarkCollection::class, 'create') && OwnerUiScope::canCreate(BookmarkCollection::class);
    }

    public function update(Authorizable $user, BookmarkCollection $bookmarkCollection): bool
    {
        return $this->hasModelPermission($user, BookmarkCollection::class, 'update') && OwnerUiScope::canMutateRecord($bookmarkCollection);
    }

    public function delete(Authorizable $user, BookmarkCollection $bookmarkCollection): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
