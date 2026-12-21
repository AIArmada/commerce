<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Signals\Features\Ingestion\Models\SignalInteractionRule;
use Illuminate\Foundation\Auth\User;

final class SignalInteractionRulePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, SignalInteractionRule::class, 'viewAny');
    }

    public function view(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalInteractionRule::class, 'view');
    }

    public function create(User $user): bool
    {
        return $this->hasModelPermission($user, SignalInteractionRule::class, 'create');
    }

    public function update(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalInteractionRule::class, 'update');
    }

    public function delete(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalInteractionRule::class, 'delete');
    }
}
