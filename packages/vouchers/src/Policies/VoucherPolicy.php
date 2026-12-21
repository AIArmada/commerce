<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use Illuminate\Auth\Access\HandlesAuthorization;

final class VoucherPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Voucher::class, 'viewAny');
    }

    public function view(mixed $user, Voucher $voucher): bool
    {
        return $this->hasModelPermission($user, Voucher::class, 'view')
            && OwnerUiScope::canAccessRecord($voucher);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, Voucher::class, 'create');
    }

    public function update(mixed $user, Voucher $voucher): bool
    {
        return $this->hasModelPermission($user, Voucher::class, 'update')
            && OwnerUiScope::canMutateRecord($voucher);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Voucher::class, 'update');
    }

    public function delete(mixed $user, Voucher $voucher): bool
    {
        return $this->hasModelPermission($user, Voucher::class, 'delete')
            && OwnerUiScope::canMutateRecord($voucher);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Voucher::class, 'delete');
    }

    public function apply(mixed $user): bool
    {
        return $this->hasModelPermission($user, Voucher::class, 'apply');
    }
}
