<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Jnt\Features\Tracking\Models\JntWebhookLog;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class JntWebhookLogPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, JntWebhookLog::class, 'viewAny') && OwnerUiScope::canCreate(JntWebhookLog::class);
    }

    public function view(Authorizable $user, JntWebhookLog $log): bool
    {
        return $this->hasModelPermission($user, JntWebhookLog::class, 'view') && OwnerUiScope::canAccessRecord($log);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, JntWebhookLog $log): bool
    {
        return false;
    }

    public function delete(Authorizable $user, JntWebhookLog $log): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, JntWebhookLog $log): bool
    {
        return false;
    }

    public function forceDelete(Authorizable $user, JntWebhookLog $log): bool
    {
        return false;
    }
}
