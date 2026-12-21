<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use Illuminate\Auth\Access\HandlesAuthorization;

final class VoucherUsagePolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, VoucherUsage::class, 'viewAny');
    }

    public function view(mixed $user, VoucherUsage $usage): bool
    {
        return $this->hasModelPermission($user, VoucherUsage::class, 'view')
            && $this->canAccessVoucher($usage);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, VoucherUsage::class, 'create');
    }

    public function update(mixed $user, VoucherUsage $usage): bool
    {
        return $this->hasModelPermission($user, VoucherUsage::class, 'update')
            && $this->canMutateVoucher($usage);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, VoucherUsage::class, 'update');
    }

    public function delete(mixed $user, VoucherUsage $usage): bool
    {
        return $this->hasModelPermission($user, VoucherUsage::class, 'delete')
            && $this->canMutateVoucher($usage);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, VoucherUsage::class, 'delete');
    }

    private function canAccessVoucher(VoucherUsage $usage): bool
    {
        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            return true;
        }

        $voucher = $usage->voucher;

        return $voucher instanceof Voucher && OwnerUiScope::canAccessRecord($voucher);
    }

    private function canMutateVoucher(VoucherUsage $usage): bool
    {
        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            return true;
        }

        $voucher = $usage->voucher;

        return $voucher instanceof Voucher && OwnerUiScope::canMutateRecord($voucher);
    }
}
