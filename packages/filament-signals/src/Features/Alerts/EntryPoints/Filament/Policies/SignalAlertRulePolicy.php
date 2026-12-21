<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;
use Illuminate\Foundation\Auth\User;

final class SignalAlertRulePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, SignalAlertRule::class, 'viewAny');
    }

    public function view(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalAlertRule::class, 'view');
    }

    public function create(User $user): bool
    {
        return $this->hasModelPermission($user, SignalAlertRule::class, 'create');
    }

    public function update(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalAlertRule::class, 'update');
    }

    public function delete(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalAlertRule::class, 'delete');
    }
}
