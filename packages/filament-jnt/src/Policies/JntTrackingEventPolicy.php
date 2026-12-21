<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Jnt\Features\Tracking\Models\JntTrackingEvent;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class JntTrackingEventPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, JntTrackingEvent::class, 'viewAny') && OwnerUiScope::canCreate(JntTrackingEvent::class);
    }

    public function view(Authorizable $user, JntTrackingEvent $event): bool
    {
        return $this->hasModelPermission($user, JntTrackingEvent::class, 'view') && OwnerUiScope::canAccessRecord($event);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, JntTrackingEvent $event): bool
    {
        return false;
    }

    public function delete(Authorizable $user, JntTrackingEvent $event): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, JntTrackingEvent $event): bool
    {
        return false;
    }

    public function forceDelete(Authorizable $user, JntTrackingEvent $event): bool
    {
        return false;
    }
}
