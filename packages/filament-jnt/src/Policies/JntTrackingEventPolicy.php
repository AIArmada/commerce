<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentJnt\Resources\JntTrackingEventResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class JntTrackingEventPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return $user->can('jnt-tracking-event.viewAny') && OwnerUiScope::canCreate(JntTrackingEventResource::getModel());
    }

    public function view(Authorizable $user, Model $event): bool
    {
        return $user->can('jnt-tracking-event.view') && OwnerUiScope::canAccessRecord($event);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, Model $event): bool
    {
        return false;
    }

    public function delete(Authorizable $user, Model $event): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, Model $event): bool
    {
        return false;
    }

    public function forceDelete(Authorizable $user, Model $event): bool
    {
        return false;
    }
}
