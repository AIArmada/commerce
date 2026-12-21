<?php

declare(strict_types=1);

namespace AIArmada\FilamentTicketing\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class TicketTypePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, TicketType::class, 'viewAny');
    }

    public function view(Authorizable $user, TicketType $ticketType): bool
    {
        return $this->hasModelPermission($user, TicketType::class, 'view') && OwnerUiScope::canAccessRecord($ticketType);
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, TicketType::class, 'create') && OwnerUiScope::canCreate(TicketType::class);
    }

    public function update(Authorizable $user, TicketType $ticketType): bool
    {
        return $this->hasModelPermission($user, TicketType::class, 'update') && OwnerUiScope::canMutateRecord($ticketType);
    }

    public function delete(Authorizable $user, TicketType $ticketType): bool
    {
        return $this->hasModelPermission($user, TicketType::class, 'delete') && OwnerUiScope::canMutateRecord($ticketType);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, TicketType $ticketType): bool
    {
        return $this->hasModelPermission($user, TicketType::class, 'restore') && OwnerUiScope::canMutateRecord($ticketType);
    }

    public function forceDelete(Authorizable $user, TicketType $ticketType): bool
    {
        return $this->hasModelPermission($user, TicketType::class, 'forceDelete') && OwnerUiScope::canMutateRecord($ticketType);
    }
}
