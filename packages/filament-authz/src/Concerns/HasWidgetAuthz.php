<?php

declare(strict_types=1);

namespace AIArmada\FilamentAuthz\Concerns;

use AIArmada\Authz\Support\UserRoleChecker;
use AIArmada\FilamentAuthz\Facades\FilamentAuthz;
use Filament\Facades\Filament;

trait HasWidgetAuthz
{
    public static function canView(): bool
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
            return parent::canView();
        }

        return method_exists($user, 'can') && $user->can($permission);
    }

    public static function getAuthzPermission(): ?string
    {
        $customPermission = static::authzPermission();

        if (is_string($customPermission) && $customPermission !== '') {
            return $customPermission;
        }

        return FilamentAuthz::getWidgetPermission(static::class);
    }

    public static function authzPermission(): ?string
    {
        return null;
    }
}
