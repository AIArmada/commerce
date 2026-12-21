<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBudgetCommitment;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateBudgetCommitmentPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateBudgetCommitment::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateBudgetCommitment $commitment): bool
    {
        return $this->hasModelPermission($user, AffiliateBudgetCommitment::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, AffiliateBudgetCommitment $commitment): bool
    {
        return false;
    }

    public function delete(Authorizable $user, AffiliateBudgetCommitment $commitment): bool
    {
        return false;
    }
}
