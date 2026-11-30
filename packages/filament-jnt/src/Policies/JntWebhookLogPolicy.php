<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Jnt\Features\Tracking\Models\JntWebhookLog;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class JntWebhookLogPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return $user->can('jnt-webhook-log.viewAny') && OwnerUiScope::canCreate(JntWebhookLog::class);
    }

    public function view(Authorizable $user, JntWebhookLog $log): bool
    {
        return $user->can('jnt-webhook-log.view') && OwnerUiScope::canAccessRecord($log);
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
