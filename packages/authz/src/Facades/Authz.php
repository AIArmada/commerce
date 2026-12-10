<?php

declare(strict_types=1);

namespace AIArmada\Authz\Facades;

use AIArmada\Authz\Features\Authorization\Api\AuthorizationApi;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \AIArmada\Authz\Features\Authorization\Api\AuthorizationApi buildPermissionKeyUsing(\Closure $callback)
 * @method static string buildPermissionKey(string $subject, string $action)
 * @method static string|int|null resolveScopeId(mixed $scope)
 * @method static mixed withScope(mixed $scope, callable $callback, ?object $user = null)
 * @method static bool userCanInScope(object $user, string $ability, mixed $scope)
 * @method static bool userHasPermissionAcrossScopes(object $user, string $ability)
 * @method static array<string, string> getCustomPermissions()
 * @method static void clearCache()
 * @method static bool shouldScopeRecordsToTenant()
 * @method static \Illuminate\Database\Eloquent\Builder applyTenantRecordScope(\Illuminate\Database\Eloquent\Builder $query)
 *
 * @see AuthorizationApi
 */
final class Authz extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return AuthorizationApi::class;
    }
}
