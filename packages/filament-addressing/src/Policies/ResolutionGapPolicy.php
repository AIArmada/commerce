<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\Addressing\Features\ResolutionGaps\Models\ResolutionGap;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentAddressing\Resources\ResolutionGapResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class ResolutionGapPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.resolution_gaps.enabled', true) && $this->hasModelPermission($user, ResolutionGap::class, 'viewAny') && OwnerUiScope::canCreate(ResolutionGapResource::getModel());
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.resolution_gaps.enabled', true) && $this->hasModelPermission($user, ResolutionGap::class, 'view') && OwnerUiScope::canAccessRecord($record, includeGlobal: true);
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.resolution_gaps.enabled', true) && ! ResolutionGapResource::isReadOnly() && $this->hasModelPermission($user, ResolutionGap::class, 'create') && OwnerUiScope::canCreate(ResolutionGapResource::getModel());
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.resolution_gaps.enabled', true) && ! ResolutionGapResource::isReadOnly() && $this->hasModelPermission($user, ResolutionGap::class, 'update') && OwnerUiScope::canMutateRecord($record);
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.resolution_gaps.enabled', true) && ! ResolutionGapResource::isReadOnly() && $this->hasModelPermission($user, ResolutionGap::class, 'delete') && OwnerUiScope::canMutateRecord($record);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
