<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Signals\Features\Reporting\Models\SignalGoal;
use Illuminate\Foundation\Auth\User;

final class SignalGoalPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, SignalGoal::class, 'viewAny');
    }

    public function view(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalGoal::class, 'view');
    }

    public function create(User $user): bool
    {
        return $this->hasModelPermission($user, SignalGoal::class, 'create');
    }

    public function update(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalGoal::class, 'update');
    }

    public function delete(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalGoal::class, 'delete');
    }
}
