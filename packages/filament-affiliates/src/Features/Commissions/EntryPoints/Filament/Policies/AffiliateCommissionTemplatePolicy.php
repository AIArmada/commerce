<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Commissions\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionTemplate;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateCommissionTemplatePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateCommissionTemplate::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateCommissionTemplate $template): bool
    {
        return $this->hasModelPermission($user, AffiliateCommissionTemplate::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateCommissionTemplate::class, 'create');
    }

    public function update(Authorizable $user, AffiliateCommissionTemplate $template): bool
    {
        return $this->hasModelPermission($user, AffiliateCommissionTemplate::class, 'update');
    }

    public function delete(Authorizable $user, AffiliateCommissionTemplate $template): bool
    {
        return $this->hasModelPermission($user, AffiliateCommissionTemplate::class, 'delete');
    }
}
