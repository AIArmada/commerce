<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Policies;

use AIArmada\Chip\Features\Collect\Models\Client;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class ClientPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Client::class, 'viewAny');
    }

    public function view(Authorizable $user, Client $client): bool
    {
        return $this->hasModelPermission($user, Client::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Client::class, 'create');
    }

    public function update(Authorizable $user, Client $client): bool
    {
        return $this->hasModelPermission($user, Client::class, 'update');
    }

    public function delete(Authorizable $user, Client $client): bool
    {
        return $this->hasModelPermission($user, Client::class, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, Client $client): bool
    {
        return $this->hasModelPermission($user, Client::class, 'restore');
    }

    public function forceDelete(Authorizable $user, Client $client): bool
    {
        return $this->hasModelPermission($user, Client::class, 'forceDelete');
    }
}
