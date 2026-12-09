<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\SocialProfiles\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentContacting\Features\SocialProfiles\EntryPoints\Filament\Resources\SocialProfileResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class SocialProfilePolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return $user->can('social-profile.viewAny') && OwnerUiScope::canCreate(SocialProfileResource::getModel());
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return $user->can('social-profile.view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return $user->can('social-profile.create') && OwnerUiScope::canCreate(SocialProfileResource::getModel());
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return $user->can('social-profile.update') && OwnerUiScope::canMutateRecord($record);
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return $user->can('social-profile.delete') && OwnerUiScope::canMutateRecord($record);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function export(Authorizable $user): bool
    {
        return $user->can('social-profile.export') && OwnerUiScope::canCreate(SocialProfileResource::getModel());
    }
}
