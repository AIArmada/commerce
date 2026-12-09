<?php

declare(strict_types=1);

namespace AIArmada\FilamentAuthz\Concerns;

use AIArmada\Authz\Support\UserRoleChecker;
use AIArmada\FilamentAuthz\Facades\FilamentAuthz;
use Filament\Facades\Filament;

trait HasPageAuthz
{
    public static function canAccess(): bool
    {
        $user = Filament::auth()?->user();

        if ($user === null) {
            return false;
        }

        $superAdminRole = config('authz.super_admin_role');

        if ($superAdminRole && UserRoleChecker::hasGlobalRole($user, $superAdminRole)) {
            return true;
        }

        $permission = static::getAuthzPermission();

        if ($permission === null) {
            return parent::canAccess();
        }

        return method_exists($user, 'can') && $user->can($permission);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess() && parent::shouldRegisterNavigation();
    }

    public static function getAuthzPermission(): ?string
    {
        $customPermission = static::authzPermission();

        if (is_string($customPermission) && $customPermission !== '') {
            return $customPermission;
        }

        return FilamentAuthz::getPagePermission(static::class);
    }

    public static function authzPermission(): ?string
    {
        return null;
    }
}
