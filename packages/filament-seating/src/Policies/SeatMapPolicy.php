<?php

declare(strict_types=1);

namespace AIArmada\FilamentSeating\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Seating\Features\Maps\Models\SeatMap as SeatMapModel;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class SeatMapPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, SeatMapModel::class, 'viewAny');
    }

    public function view(Authorizable $user, SeatMapModel $seatMap): bool
    {
        return $this->hasModelPermission($user, SeatMapModel::class, 'view') && OwnerUiScope::canAccessRecord($seatMap, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, SeatMapModel::class, 'create') && OwnerUiScope::canCreate(SeatMapModel::class);
    }

    public function update(Authorizable $user, SeatMapModel $seatMap): bool
    {
        return $this->hasModelPermission($user, SeatMapModel::class, 'update') && OwnerUiScope::canMutateRecord($seatMap);
    }

    public function delete(Authorizable $user, SeatMapModel $seatMap): bool
    {
        return $this->hasModelPermission($user, SeatMapModel::class, 'delete') && OwnerUiScope::canMutateRecord($seatMap);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, SeatMapModel $seatMap): bool
    {
        return $this->hasModelPermission($user, SeatMapModel::class, 'restore') && OwnerUiScope::canMutateRecord($seatMap);
    }

    public function forceDelete(Authorizable $user, SeatMapModel $seatMap): bool
    {
        return $this->hasModelPermission($user, SeatMapModel::class, 'forceDelete') && OwnerUiScope::canMutateRecord($seatMap);
    }
}
