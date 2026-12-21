<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization;

use AIArmada\Authz\Features\Authorization\Api\AssignedRoleIdsQuery;
use AIArmada\Authz\Features\Authorization\Api\AuthorizationApi;
use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\Authz\Features\Authorization\EntryPoints\Console\SuperAdminCommand;
use AIArmada\Authz\Features\Authorization\EntryPoints\Console\SyncAuthzCommand;
use AIArmada\Authz\Features\Authorization\Queries\DatabaseAssignedRoleIdsQuery;
use AIArmada\Authz\Features\Authorization\Support\AuthzScopeContext;
use AIArmada\Authz\Services\PermissionKeyBuilder;
use AIArmada\Authz\Services\WildcardPermissionResolver;
use AIArmada\Authz\Support\CommandProhibitor;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        CommandProhibitor::register([SuperAdminCommand::class, SyncAuthzCommand::class]);
        $app->scoped(AuthzScopeContext::class);
        $app->singleton(PermissionKeyBuilder::class);
        $app->singleton(WildcardPermissionResolver::class);
        $app->singleton(Authz::class);
        $app->bind(AssignedRoleIdsQuery::class, DatabaseAssignedRoleIdsQuery::class);
        $app->bind(RoleAdministrationApi::class, RoleAdministration::class);
        $app->singleton(AuthorizationApi::class, static fn (Application $app): AuthorizationApi => $app->make(Authz::class));
    }
}
