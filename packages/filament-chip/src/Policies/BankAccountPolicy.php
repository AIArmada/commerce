<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Policies;

use AIArmada\Chip\Features\Payouts\Models\BankAccount;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class BankAccountPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, BankAccount::class, 'viewAny');
    }

    public function view(Authorizable $user, BankAccount $bankAccount): bool
    {
        return $this->hasModelPermission($user, BankAccount::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, BankAccount::class, 'create');
    }

    public function update(Authorizable $user, BankAccount $bankAccount): bool
    {
        return $this->hasModelPermission($user, BankAccount::class, 'update');
    }

    public function delete(Authorizable $user, BankAccount $bankAccount): bool
    {
        return $this->hasModelPermission($user, BankAccount::class, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, BankAccount $bankAccount): bool
    {
        return $this->hasModelPermission($user, BankAccount::class, 'restore');
    }

    public function forceDelete(Authorizable $user, BankAccount $bankAccount): bool
    {
        return $this->hasModelPermission($user, BankAccount::class, 'forceDelete');
    }
}
