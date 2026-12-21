<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Policies;

use AIArmada\Chip\Features\Statements\Models\CompanyStatement;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class CompanyStatementPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, CompanyStatement::class, 'viewAny');
    }

    public function view(Authorizable $user, CompanyStatement $companyStatement): bool
    {
        return $this->hasModelPermission($user, CompanyStatement::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, CompanyStatement::class, 'create');
    }

    public function update(Authorizable $user, CompanyStatement $companyStatement): bool
    {
        return $this->hasModelPermission($user, CompanyStatement::class, 'update');
    }

    public function delete(Authorizable $user, CompanyStatement $companyStatement): bool
    {
        return $this->hasModelPermission($user, CompanyStatement::class, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, CompanyStatement $companyStatement): bool
    {
        return $this->hasModelPermission($user, CompanyStatement::class, 'restore');
    }

    public function forceDelete(Authorizable $user, CompanyStatement $companyStatement): bool
    {
        return $this->hasModelPermission($user, CompanyStatement::class, 'forceDelete');
    }
}
