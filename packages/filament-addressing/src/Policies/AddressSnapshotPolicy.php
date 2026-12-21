<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\Addressing\Features\AddressLifecycle\Models\AddressSnapshot;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentAddressing\Resources\AddressSnapshotResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class AddressSnapshotPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.snapshots.enabled', false) && $this->hasModelPermission($user, AddressSnapshot::class, 'viewAny') && OwnerUiScope::canCreate(AddressSnapshotResource::getModel());
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.snapshots.enabled', false) && $this->hasModelPermission($user, AddressSnapshot::class, 'view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return false;
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
