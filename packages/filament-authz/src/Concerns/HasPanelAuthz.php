<?php

declare(strict_types=1);

namespace AIArmada\FilamentAuthz\Concerns;

use AIArmada\Authz\Support\UserRoleChecker;
use AIArmada\FilamentAuthz\Authz;
use Filament\Panel;

trait HasPanelAuthz
{
    public function canAccessPanel(Panel $panel): bool
    {
        $superAdminRole = config('authz.super_admin_role');

        if ($superAdminRole && UserRoleChecker::hasGlobalRole($this, $superAdminRole)) {
            return true;
        }

        $prefix = (string) config('filament-authz.panels.prefix', 'panel');
        $panelPermission = app(Authz::class)->buildPermissionKey($prefix, $panel->getId());

        return $this->can($panelPermission);
    }
}
