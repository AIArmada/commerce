<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateProgramPolicyVersionPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateProgramPolicyVersion::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateProgramPolicyVersion $version): bool
    {
        return $this->hasModelPermission($user, AffiliateProgramPolicyVersion::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateProgramPolicyVersion::class, 'create');
    }

    public function update(Authorizable $user, AffiliateProgramPolicyVersion $version): bool
    {
        return $this->hasModelPermission($user, AffiliateProgramPolicyVersion::class, 'update');
    }

    public function delete(Authorizable $user, AffiliateProgramPolicyVersion $version): bool
    {
        return false;
    }
}
