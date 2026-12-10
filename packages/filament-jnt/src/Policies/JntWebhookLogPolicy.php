<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt\Policies;

use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class JntWebhookLogPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return $user->can('jnt-webhook-log.viewAny') && OwnerUiScope::canCreate(app(ReadWebhookCalls::class)->modelClass(), 'jnt.owner');
    }

    public function view(Authorizable $user, Model $log): bool
    {
        return $user->can('jnt-webhook-log.view') && OwnerUiScope::canAccessRecord($log, null, 'jnt.owner');
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, Model $log): bool
    {
        return false;
    }

    public function delete(Authorizable $user, Model $log): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, Model $log): bool
    {
        return false;
    }

    public function forceDelete(Authorizable $user, Model $log): bool
    {
        return false;
    }
}
