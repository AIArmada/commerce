<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use Illuminate\Foundation\Auth\User;

final class SignalSegmentPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, SignalSegment::class, 'viewAny');
    }

    public function view(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalSegment::class, 'view');
    }

    public function create(User $user): bool
    {
        return $this->hasModelPermission($user, SignalSegment::class, 'create');
    }

    public function update(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalSegment::class, 'update');
    }

    public function delete(User $user, mixed $model): bool
    {
        return $this->hasModelPermission($user, SignalSegment::class, 'delete');
    }
}
