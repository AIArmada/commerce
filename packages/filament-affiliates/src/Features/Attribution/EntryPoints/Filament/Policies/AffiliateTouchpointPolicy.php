<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateTouchpointPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateTouchpoint::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateTouchpoint $touchpoint): bool
    {
        return $this->hasModelPermission($user, AffiliateTouchpoint::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, AffiliateTouchpoint $touchpoint): bool
    {
        return false;
    }

    public function delete(Authorizable $user, AffiliateTouchpoint $touchpoint): bool
    {
        return false;
    }
}
