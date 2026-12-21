<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Upline\Models\AffiliateUpline;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateUplinePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateUpline::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateUpline $upline): bool
    {
        return $this->hasModelPermission($user, AffiliateUpline::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, AffiliateUpline $upline): bool
    {
        return false;
    }

    public function delete(Authorizable $user, AffiliateUpline $upline): bool
    {
        return false;
    }
}
