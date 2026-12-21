<?php

declare(strict_types=1);

namespace AIArmada\Docs\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Docs\Features\Delivery\Models\DocEmailTemplate;
use Illuminate\Auth\Access\HandlesAuthorization;

final class DocEmailTemplatePolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocEmailTemplate::class, 'viewAny');
    }

    public function view(mixed $user, DocEmailTemplate $emailTemplate): bool
    {
        return $this->hasModelPermission($user, DocEmailTemplate::class, 'view')
            && OwnerUiScope::canAccessRecord($emailTemplate);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocEmailTemplate::class, 'create');
    }

    public function update(mixed $user, DocEmailTemplate $emailTemplate): bool
    {
        return $this->hasModelPermission($user, DocEmailTemplate::class, 'update')
            && OwnerUiScope::canMutateRecord($emailTemplate);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocEmailTemplate::class, 'update');
    }

    public function delete(mixed $user, DocEmailTemplate $emailTemplate): bool
    {
        return $this->hasModelPermission($user, DocEmailTemplate::class, 'delete')
            && OwnerUiScope::canMutateRecord($emailTemplate);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocEmailTemplate::class, 'delete');
    }
}
