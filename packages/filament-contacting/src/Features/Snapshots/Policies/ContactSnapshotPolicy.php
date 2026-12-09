<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\Snapshots\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentContacting\Features\Snapshots\EntryPoints\Filament\Resources\ContactSnapshotResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class ContactSnapshotPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return $user->can('contact-snapshot.viewAny') && OwnerUiScope::canCreate(ContactSnapshotResource::getModel());
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return $user->can('contact-snapshot.view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return false;
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function export(Authorizable $user): bool
    {
        return $user->can('contact-snapshot.export') && OwnerUiScope::canCreate(ContactSnapshotResource::getModel());
    }
}
