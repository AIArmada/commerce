<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramCreative;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateProgramCreativePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasGeneralContext()
            && $this->hasModelPermission($user, AffiliateProgramCreative::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateProgramCreative $creative): bool
    {
        return $this->hasGeneralContext()
            && $this->hasModelPermission($user, AffiliateProgramCreative::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasGeneralContext()
            && $this->hasModelPermission($user, AffiliateProgramCreative::class, 'create');
    }

    public function update(Authorizable $user, AffiliateProgramCreative $creative): bool
    {
        return $this->hasGeneralContext()
            && $this->hasModelPermission($user, AffiliateProgramCreative::class, 'update');
    }

    public function delete(Authorizable $user, AffiliateProgramCreative $creative): bool
    {
        return $this->hasGeneralContext()
            && $this->hasModelPermission($user, AffiliateProgramCreative::class, 'delete');
    }

    private function hasGeneralContext(): bool
    {
        return ! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled || OwnerContext::isExplicitGlobal();
    }
}
