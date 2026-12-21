<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Policies;

use AIArmada\Chip\Features\Payouts\Models\SendInstruction;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class SendInstructionPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, SendInstruction::class, 'viewAny');
    }

    public function view(Authorizable $user, SendInstruction $sendInstruction): bool
    {
        return $this->hasModelPermission($user, SendInstruction::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, SendInstruction::class, 'create');
    }

    public function update(Authorizable $user, SendInstruction $sendInstruction): bool
    {
        return $this->hasModelPermission($user, SendInstruction::class, 'update');
    }

    public function delete(Authorizable $user, SendInstruction $sendInstruction): bool
    {
        return $this->hasModelPermission($user, SendInstruction::class, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, SendInstruction $sendInstruction): bool
    {
        return $this->hasModelPermission($user, SendInstruction::class, 'restore');
    }

    public function forceDelete(Authorizable $user, SendInstruction $sendInstruction): bool
    {
        return $this->hasModelPermission($user, SendInstruction::class, 'forceDelete');
    }
}
