<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\Snapshots\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Contacting\Features\Snapshots\Models\ContactSnapshot;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class ContactSnapshotPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return $user->can('contact-snapshot.viewAny') && OwnerUiScope::canCreate(ContactSnapshot::class);
    }

    public function view(Authorizable $user, ContactSnapshot $record): bool
    {
        return $user->can('contact-snapshot.view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, ContactSnapshot $record): bool
    {
        return false;
    }

    public function delete(Authorizable $user, ContactSnapshot $record): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function export(Authorizable $user): bool
    {
        return $user->can('contact-snapshot.export') && OwnerUiScope::canCreate(ContactSnapshot::class);
    }
}
