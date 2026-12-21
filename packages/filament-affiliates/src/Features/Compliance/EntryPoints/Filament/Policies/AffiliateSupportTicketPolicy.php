<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Compliance\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Support\Models\AffiliateSupportTicket;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateSupportTicketPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateSupportTicket::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateSupportTicket $ticket): bool
    {
        return $this->hasModelPermission($user, AffiliateSupportTicket::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateSupportTicket::class, 'create');
    }

    public function update(Authorizable $user, AffiliateSupportTicket $ticket): bool
    {
        return $this->hasModelPermission($user, AffiliateSupportTicket::class, 'update');
    }

    public function delete(Authorizable $user, AffiliateSupportTicket $ticket): bool
    {
        return $this->hasModelPermission($user, AffiliateSupportTicket::class, 'delete');
    }
}
