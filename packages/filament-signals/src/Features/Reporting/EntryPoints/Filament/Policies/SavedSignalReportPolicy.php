<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use Illuminate\Foundation\Auth\User;

final class SavedSignalReportPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, SavedSignalReport::class, 'viewAny');
    }

    public function view(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SavedSignalReport::class, 'view');
    }

    public function create(User $user): bool
    {
        return $this->hasModelPermission($user, SavedSignalReport::class, 'create');
    }

    public function update(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SavedSignalReport::class, 'update');
    }

    public function delete(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SavedSignalReport::class, 'delete');
    }
}
