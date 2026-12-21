<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Upline\Models\AffiliateRank;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateRankPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateRank::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateRank $rank): bool
    {
        return $this->hasModelPermission($user, AffiliateRank::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateRank::class, 'create');
    }

    public function update(Authorizable $user, AffiliateRank $rank): bool
    {
        return $this->hasModelPermission($user, AffiliateRank::class, 'update');
    }

    public function delete(Authorizable $user, AffiliateRank $rank): bool
    {
        return $this->hasModelPermission($user, AffiliateRank::class, 'delete');
    }
}
