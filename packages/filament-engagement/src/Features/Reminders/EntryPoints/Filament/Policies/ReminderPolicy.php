<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Reminders\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Engagement\Features\Reminders\Models\Reminder;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class ReminderPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Reminder::class, 'viewAny') && OwnerUiScope::canCreate(Reminder::class);
    }

    public function view(Authorizable $user, Reminder $reminder): bool
    {
        return $this->hasModelPermission($user, Reminder::class, 'view') && OwnerUiScope::canAccessRecord($reminder, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, Reminder $reminder): bool
    {
        return $this->hasModelPermission($user, Reminder::class, 'update') && OwnerUiScope::canMutateRecord($reminder);
    }

    public function delete(Authorizable $user, Reminder $reminder): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
