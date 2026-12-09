<?php

declare(strict_types=1);

namespace AIArmada\FilamentAuthz\Concerns;

use AIArmada\Authz\Support\UserRoleChecker;
use Filament\Facades\Filament;

trait CanBeImpersonated
{
    public function canImpersonate(): bool
    {
        $superAdminRole = config('authz.super_admin_role');

        if ($superAdminRole) {
            return UserRoleChecker::hasGlobalRole($this, $superAdminRole);
        }

        return false;
    }

    public function canBeImpersonated(): bool
    {
        $superAdminRole = config('authz.super_admin_role');

        if ($superAdminRole && UserRoleChecker::hasGlobalRole($this, $superAdminRole)) {
            return false;
        }

        $currentUser = Filament::auth()->user();

        if ($currentUser !== null
            && $currentUser::class === static::class
            && (string) $currentUser->getAuthIdentifier() === (string) $this->getAuthIdentifier()) {
            return false;
        }

        return true;
    }
}
