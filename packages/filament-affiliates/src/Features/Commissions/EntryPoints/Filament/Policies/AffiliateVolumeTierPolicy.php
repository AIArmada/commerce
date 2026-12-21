<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Commissions\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateVolumeTierPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateVolumeTier::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateVolumeTier $tier): bool
    {
        return $this->hasModelPermission($user, AffiliateVolumeTier::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateVolumeTier::class, 'create');
    }

    public function update(Authorizable $user, AffiliateVolumeTier $tier): bool
    {
        return $this->hasModelPermission($user, AffiliateVolumeTier::class, 'update');
    }

    public function delete(Authorizable $user, AffiliateVolumeTier $tier): bool
    {
        return $this->hasModelPermission($user, AffiliateVolumeTier::class, 'delete');
    }
}
