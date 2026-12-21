<?php

declare(strict_types=1);

namespace AIArmada\Docs\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Docs\Models\Doc;
use Illuminate\Auth\Access\HandlesAuthorization;

final class DocPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Doc::class, 'viewAny');
    }

    public function view(mixed $user, Doc $doc): bool
    {
        return $this->hasModelPermission($user, Doc::class, 'view')
            && OwnerUiScope::canAccessRecord($doc);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, Doc::class, 'create');
    }

    public function update(mixed $user, Doc $doc): bool
    {
        return $this->hasModelPermission($user, Doc::class, 'update')
            && OwnerUiScope::canMutateRecord($doc);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Doc::class, 'update');
    }

    public function delete(mixed $user, Doc $doc): bool
    {
        return $this->hasModelPermission($user, Doc::class, 'delete')
            && OwnerUiScope::canMutateRecord($doc);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Doc::class, 'delete');
    }
}
