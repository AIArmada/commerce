<?php

declare(strict_types=1);

namespace AIArmada\Docs\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Docs\Features\Approvals\Models\DocApproval;
use Illuminate\Auth\Access\HandlesAuthorization;

final class DocApprovalPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocApproval::class, 'viewAny');
    }

    public function view(mixed $user, DocApproval $approval): bool
    {
        return $this->hasModelPermission($user, DocApproval::class, 'view')
            && OwnerUiScope::canAccessRecord($approval);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocApproval::class, 'create');
    }

    public function update(mixed $user, DocApproval $approval): bool
    {
        return $this->hasModelPermission($user, DocApproval::class, 'update')
            && OwnerUiScope::canMutateRecord($approval);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocApproval::class, 'update');
    }

    public function delete(mixed $user, DocApproval $approval): bool
    {
        return $this->hasModelPermission($user, DocApproval::class, 'delete')
            && OwnerUiScope::canMutateRecord($approval);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocApproval::class, 'delete');
    }

    public function approve(mixed $user, DocApproval $approval): bool
    {
        return $this->hasModelPermission($user, DocApproval::class, 'approve')
            && OwnerUiScope::canMutateRecord($approval);
    }
}
