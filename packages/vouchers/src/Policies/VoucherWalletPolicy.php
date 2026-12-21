<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Vouchers\Features\Wallet\Models\VoucherWallet;
use Illuminate\Auth\Access\HandlesAuthorization;

final class VoucherWalletPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, VoucherWallet::class, 'viewAny');
    }

    public function view(mixed $user, VoucherWallet $wallet): bool
    {
        return $this->hasModelPermission($user, VoucherWallet::class, 'view')
            && OwnerUiScope::canAccessRecord($wallet);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, VoucherWallet::class, 'create');
    }

    public function update(mixed $user, VoucherWallet $wallet): bool
    {
        return $this->hasModelPermission($user, VoucherWallet::class, 'update')
            && OwnerUiScope::canMutateRecord($wallet);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, VoucherWallet::class, 'update');
    }

    public function delete(mixed $user, VoucherWallet $wallet): bool
    {
        return $this->hasModelPermission($user, VoucherWallet::class, 'delete')
            && OwnerUiScope::canMutateRecord($wallet);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, VoucherWallet::class, 'delete');
    }
}
