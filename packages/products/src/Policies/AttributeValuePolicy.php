<?php

declare(strict_types=1);

namespace AIArmada\Products\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Products\Models\AttributeValue;
use AIArmada\Products\Policies\Concerns\HandlesOwnerScoping;
use Illuminate\Auth\Access\HandlesAuthorization;

final class AttributeValuePolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOwnerScoping;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, AttributeValue::class, 'viewAny');
    }

    public function view(mixed $user, AttributeValue $value): bool
    {
        return $this->hasModelPermission($user, AttributeValue::class, 'view')
            && $this->canAccess($value);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, AttributeValue::class, 'create');
    }

    public function update(mixed $user, AttributeValue $value): bool
    {
        return $this->hasModelPermission($user, AttributeValue::class, 'update')
            && $this->canAccess($value);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, AttributeValue::class, 'update');
    }

    public function delete(mixed $user, AttributeValue $value): bool
    {
        return $this->hasModelPermission($user, AttributeValue::class, 'delete')
            && $this->canAccess($value);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, AttributeValue::class, 'delete');
    }
}
