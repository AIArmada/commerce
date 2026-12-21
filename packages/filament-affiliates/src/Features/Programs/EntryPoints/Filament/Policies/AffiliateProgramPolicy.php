<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateProgramPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateProgram::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateProgram $program): bool
    {
        return $this->hasModelPermission($user, AffiliateProgram::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateProgram::class, 'create');
    }

    public function update(Authorizable $user, AffiliateProgram $program): bool
    {
        return $this->hasModelPermission($user, AffiliateProgram::class, 'update');
    }

    public function delete(Authorizable $user, AffiliateProgram $program): bool
    {
        return $this->hasModelPermission($user, AffiliateProgram::class, 'delete');
    }
}
