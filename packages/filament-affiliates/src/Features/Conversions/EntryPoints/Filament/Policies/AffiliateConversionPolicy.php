<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

class AffiliateConversionPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateConversion::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateConversion $conversion): bool
    {
        return $this->hasModelPermission($user, AffiliateConversion::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, AffiliateConversion $conversion): bool
    {
        return $this->hasModelPermission($user, AffiliateConversion::class, 'update');
    }

    public function delete(Authorizable $user, AffiliateConversion $conversion): bool
    {
        return false;
    }
}
