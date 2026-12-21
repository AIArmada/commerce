<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class ResponsePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Response::class, 'viewAny') && OwnerUiScope::canCreate(Response::class);
    }

    public function view(Authorizable $user, Response $response): bool
    {
        return $this->hasModelPermission($user, Response::class, 'view') && OwnerUiScope::canAccessRecord($response, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, Response $response): bool
    {
        return $this->hasModelPermission($user, Response::class, 'update') && OwnerUiScope::canMutateRecord($response);
    }

    public function delete(Authorizable $user, Response $response): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
