<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Fraud\EntryPoints\Filament\Policies;

use Illuminate\Contracts\Auth\Access\Authorizable;

class AffiliateFraudSignalPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return $user->can('affiliates.fraud.view-any')
            || $user->can('affiliate.viewAny')
            || $user->can('affiliate.approve');
    }

    public function view(Authorizable $user, mixed $signal): bool
    {
        return $user->can('affiliates.fraud.view')
            || $user->can('affiliate.view')
            || $user->can('affiliate.approve');
    }

    public function create(Authorizable $user): bool
    {
        return $user->can('affiliates.fraud.create');
    }

    public function update(Authorizable $user, mixed $signal): bool
    {
        return $user->can('affiliates.fraud.update') || $user->can('affiliate.approve');
    }

    public function delete(Authorizable $user, mixed $signal): bool
    {
        return $user->can('affiliates.fraud.delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return $user->can('affiliates.fraud.delete-any');
    }

    public function forceDelete(Authorizable $user, mixed $signal): bool
    {
        return $user->can('affiliates.fraud.force-delete');
    }

    public function forceDeleteAny(Authorizable $user): bool
    {
        return $user->can('affiliates.fraud.force-delete-any');
    }

    public function restore(Authorizable $user, mixed $signal): bool
    {
        return $user->can('affiliates.fraud.restore');
    }

    public function restoreAny(Authorizable $user): bool
    {
        return $user->can('affiliates.fraud.restore-any');
    }

    public function reorder(Authorizable $user): bool
    {
        return $user->can('affiliates.fraud.reorder');
    }
}
