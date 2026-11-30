<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\SocialProfiles\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class SocialProfilePolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return $user->can('social-profile.viewAny') && OwnerUiScope::canCreate(SocialProfile::class);
    }

    public function view(Authorizable $user, SocialProfile $record): bool
    {
        return $user->can('social-profile.view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return $user->can('social-profile.create') && OwnerUiScope::canCreate(SocialProfile::class);
    }

    public function update(Authorizable $user, SocialProfile $record): bool
    {
        return $user->can('social-profile.update') && OwnerUiScope::canMutateRecord($record);
    }

    public function delete(Authorizable $user, SocialProfile $record): bool
    {
        return $user->can('social-profile.delete') && OwnerUiScope::canMutateRecord($record);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function export(Authorizable $user): bool
    {
        return $user->can('social-profile.export') && OwnerUiScope::canCreate(SocialProfile::class);
    }
}
