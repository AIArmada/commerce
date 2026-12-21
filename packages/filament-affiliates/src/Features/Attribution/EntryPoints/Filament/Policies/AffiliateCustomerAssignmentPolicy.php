<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateCustomerAssignmentPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateCustomerAssignment::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateCustomerAssignment $assignment): bool
    {
        return $this->hasModelPermission($user, AffiliateCustomerAssignment::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, AffiliateCustomerAssignment $assignment): bool
    {
        return $this->hasModelPermission($user, AffiliateCustomerAssignment::class, 'update');
    }

    public function delete(Authorizable $user, AffiliateCustomerAssignment $assignment): bool
    {
        return false;
    }
}
