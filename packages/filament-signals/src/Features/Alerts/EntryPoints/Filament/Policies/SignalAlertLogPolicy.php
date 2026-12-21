<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertLog;
use Illuminate\Foundation\Auth\User;

final class SignalAlertLogPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, SignalAlertLog::class, 'viewAny');
    }

    public function view(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalAlertLog::class, 'view');
    }

    public function update(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalAlertLog::class, 'update');
    }

    public function updateAny(User $user): bool
    {
        return $this->hasModelPermission($user, SignalAlertLog::class, 'update');
    }

    public function delete(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalAlertLog::class, 'delete');
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasModelPermission($user, SignalAlertLog::class, 'delete');
    }
}
