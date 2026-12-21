<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Fraud\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

class AffiliateFraudSignalPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateFraudSignal::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateFraudSignal $signal): bool
    {
        return $this->hasModelPermission($user, AffiliateFraudSignal::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, AffiliateFraudSignal $signal): bool
    {
        return $this->hasModelPermission($user, AffiliateFraudSignal::class, 'update');
    }

    public function delete(Authorizable $user, AffiliateFraudSignal $signal): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateFraudSignal::class, 'deleteAny');
    }

    public function forceDelete(Authorizable $user, AffiliateFraudSignal $signal): bool
    {
        return $this->hasModelPermission($user, AffiliateFraudSignal::class, 'forceDelete');
    }

    public function forceDeleteAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateFraudSignal::class, 'forceDeleteAny');
    }

    public function restore(Authorizable $user, AffiliateFraudSignal $signal): bool
    {
        return $this->hasModelPermission($user, AffiliateFraudSignal::class, 'restore');
    }

    public function restoreAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateFraudSignal::class, 'restoreAny');
    }

    public function reorder(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateFraudSignal::class, 'reorder');
    }
}
