<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentAddressing\Resources\ResolutionGapResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class ResolutionGapPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.resolution_gaps.enabled', true) && $user->can('resolution-gap.viewAny') && OwnerUiScope::canCreate(ResolutionGapResource::getModel());
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.resolution_gaps.enabled', true) && $user->can('resolution-gap.view') && OwnerUiScope::canAccessRecord($record, includeGlobal: true);
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.resolution_gaps.enabled', true) && ! ResolutionGapResource::isReadOnly() && $user->can('resolution-gap.create') && OwnerUiScope::canCreate(ResolutionGapResource::getModel());
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.resolution_gaps.enabled', true) && ! ResolutionGapResource::isReadOnly() && $user->can('resolution-gap.update') && OwnerUiScope::canMutateRecord($record);
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.resolution_gaps.enabled', true) && ! ResolutionGapResource::isReadOnly() && $user->can('resolution-gap.delete') && OwnerUiScope::canMutateRecord($record);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
