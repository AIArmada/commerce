<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Promotions\Models\Promotion;
use Illuminate\Auth\Access\HandlesAuthorization;

final class PromotionPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Promotion::class, 'viewAny');
    }

    public function view(mixed $user, Promotion $promotion): bool
    {
        return $this->hasModelPermission($user, Promotion::class, 'view')
            && OwnerUiScope::canAccessRecord($promotion);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, Promotion::class, 'create');
    }

    public function update(mixed $user, Promotion $promotion): bool
    {
        return $this->hasModelPermission($user, Promotion::class, 'update')
            && OwnerUiScope::canMutateRecord($promotion);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Promotion::class, 'update');
    }

    public function delete(mixed $user, Promotion $promotion): bool
    {
        return $this->hasModelPermission($user, Promotion::class, 'delete')
            && OwnerUiScope::canMutateRecord($promotion);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Promotion::class, 'delete');
    }
}
