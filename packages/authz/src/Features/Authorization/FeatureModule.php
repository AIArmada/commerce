<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization;

use AIArmada\Authz\Features\Authorization\Actions\DeleteScopeForModel;
use AIArmada\Authz\Features\Authorization\Api\AuthorizationApi;
use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\Authz\Features\Authorization\Api\ScopeDeletion;
use AIArmada\Authz\Features\Authorization\EntryPoints\Console\SuperAdminCommand;
use AIArmada\Authz\Features\Authorization\EntryPoints\Console\SyncAuthzCommand;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Features\Authorization\Support\AuthzScopeContext;
use AIArmada\Authz\Features\Authorization\Support\AuthzScopeTeamResolver;
use AIArmada\Authz\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Authz\Services\PermissionKeyBuilder;
use AIArmada\Authz\Services\WildcardPermissionResolver;
use AIArmada\Authz\Support\CommandProhibitor;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerContextTeamResolver;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;
use Spatie\Permission\Contracts\PermissionsTeamResolver;
use Spatie\Permission\DefaultTeamResolver;
use Spatie\Permission\Models\Permission as SpatiePermission;
use Spatie\Permission\Models\Role as SpatieRole;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $this->configureSpatiePermissions();
        $this->registerTeamResolver($app);

        CommandProhibitor::register([SuperAdminCommand::class, SyncAuthzCommand::class]);
        $app->scoped(AuthzScopeContext::class);
        $app->singleton(PermissionKeyBuilder::class);
        $app->singleton(WildcardPermissionResolver::class);
        $app->singleton(Authz::class);
        $app->bind(RoleAdministrationApi::class, RoleAdministration::class);
        $app->bind(ScopeDeletion::class, DeleteScopeForModel::class);
        $app->singleton(AuthorizationApi::class, static fn (Application $app): AuthorizationApi => $app->make(Authz::class));
    }

    public function boot(Application $app): void
    {
        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                SuperAdminCommand::class,
                SyncAuthzCommand::class,
            ]);
        });
    }

    private function configureSpatiePermissions(): void
    {
        if (
            config('permission.models.permission') === null
            || config('permission.models.permission') === SpatiePermission::class
        ) {
            config()->set('permission.models.permission', Permission::class);
        }

        if (
            config('permission.models.role') === null
            || config('permission.models.role') === SpatieRole::class
        ) {
            config()->set('permission.models.role', Role::class);
        }
    }

    private function registerTeamResolver(Application $app): void
    {
        if (config('authz.scopes.enabled', false)) {
            $this->setTeamResolverConfig(AuthzScopeTeamResolver::class);
            $app->singleton(PermissionsTeamResolver::class, AuthzScopeTeamResolver::class);

            return;
        }

        if (! class_exists(OwnerContext::class)) {
            return;
        }

        if (! config('permission.teams', false)) {
            return;
        }

        $this->setTeamResolverConfig(OwnerContextTeamResolver::class);
        $app->singleton(PermissionsTeamResolver::class, OwnerContextTeamResolver::class);
    }

    /**
     * Spatie's PermissionRegistrar news its team resolver from the
     * `permission.team_resolver` config value, so the container binding alone
     * is inert. Only fill in the default; an explicit host choice wins.
     *
     * @param  class-string  $resolver
     */
    private function setTeamResolverConfig(string $resolver): void
    {
        $configured = config('permission.team_resolver');

        if ($configured === null || $configured === DefaultTeamResolver::class) {
            config()->set('permission.team_resolver', $resolver);
        }
    }
}
