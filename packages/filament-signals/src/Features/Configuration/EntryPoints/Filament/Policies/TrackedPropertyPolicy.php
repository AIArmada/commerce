<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Foundation\Auth\User;

final class TrackedPropertyPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, TrackedProperty::class, 'viewAny');
    }

    public function view(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, TrackedProperty::class, 'view');
    }

    public function create(User $user): bool
    {
        return $this->hasModelPermission($user, TrackedProperty::class, 'create');
    }

    public function update(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, TrackedProperty::class, 'update');
    }

    public function delete(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, TrackedProperty::class, 'delete');
    }
}
