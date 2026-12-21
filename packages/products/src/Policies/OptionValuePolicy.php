<?php

declare(strict_types=1);

namespace AIArmada\Products\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Products\Models\OptionValue;
use AIArmada\Products\Policies\Concerns\HandlesOwnerScoping;
use Illuminate\Auth\Access\HandlesAuthorization;

final class OptionValuePolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOwnerScoping;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, OptionValue::class, 'viewAny');
    }

    public function view(mixed $user, OptionValue $value): bool
    {
        return $this->hasModelPermission($user, OptionValue::class, 'view')
            && $this->canAccess($value);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, OptionValue::class, 'create');
    }

    public function update(mixed $user, OptionValue $value): bool
    {
        return $this->hasModelPermission($user, OptionValue::class, 'update')
            && $this->canAccess($value);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, OptionValue::class, 'update');
    }

    public function delete(mixed $user, OptionValue $value): bool
    {
        return $this->hasModelPermission($user, OptionValue::class, 'delete')
            && $this->canAccess($value);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, OptionValue::class, 'delete');
    }
}
