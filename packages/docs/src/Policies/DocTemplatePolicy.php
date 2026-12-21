<?php

declare(strict_types=1);

namespace AIArmada\Docs\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Docs\Features\Templates\Models\DocTemplate;
use Illuminate\Auth\Access\HandlesAuthorization;

final class DocTemplatePolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocTemplate::class, 'viewAny');
    }

    public function view(mixed $user, DocTemplate $template): bool
    {
        return $this->hasModelPermission($user, DocTemplate::class, 'view')
            && OwnerUiScope::canAccessRecord($template);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocTemplate::class, 'create');
    }

    public function update(mixed $user, DocTemplate $template): bool
    {
        return $this->hasModelPermission($user, DocTemplate::class, 'update')
            && OwnerUiScope::canMutateRecord($template);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocTemplate::class, 'update');
    }

    public function delete(mixed $user, DocTemplate $template): bool
    {
        return $this->hasModelPermission($user, DocTemplate::class, 'delete')
            && OwnerUiScope::canMutateRecord($template);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, DocTemplate::class, 'delete');
    }
}
