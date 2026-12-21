<?php

declare(strict_types=1);

namespace AIArmada\Docs\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Docs\Features\Numbering\Models\DocSequence;
use Illuminate\Auth\Access\HandlesAuthorization;

final class DocSequencePolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocSequence::class, 'viewAny');
    }

    public function view(mixed $user, DocSequence $sequence): bool
    {
        return $this->hasModelPermission($user, DocSequence::class, 'view')
            && OwnerUiScope::canAccessRecord($sequence);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocSequence::class, 'create');
    }

    public function update(mixed $user, DocSequence $sequence): bool
    {
        return $this->hasModelPermission($user, DocSequence::class, 'update')
            && OwnerUiScope::canMutateRecord($sequence);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocSequence::class, 'update');
    }

    public function delete(mixed $user, DocSequence $sequence): bool
    {
        return $this->hasModelPermission($user, DocSequence::class, 'delete')
            && OwnerUiScope::canMutateRecord($sequence);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocSequence::class, 'delete');
    }
}
