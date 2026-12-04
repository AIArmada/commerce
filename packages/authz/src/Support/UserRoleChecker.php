<?php

declare(strict_types=1);

namespace AIArmada\Authz\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use WeakMap;

final class UserRoleChecker
{
    /**
     * Request-scoped verdict cache keyed by model identity and role name.
     *
     * @var array<string, bool>
     */
    private static array $globalRoleCache = [];

    /**
     * Request-scoped verdict cache for non-model users.
     *
     * @var WeakMap<object, array<string, bool>>|null
     */
    private static ?WeakMap $objectRoleCache = null;

    public static function hasRole(mixed $user, string $role): bool
    {
        return is_object($user)
            && method_exists($user, 'hasRole')
            && (bool) $user->hasRole($role);
    }

    /**
     * Check a persisted global role definition and global assignment,
     * independently of the active scope. Scoped assignments never qualify.
     */
    public static function hasGlobalRole(mixed $user, string $role): bool
    {
        if (! is_object($user) || ! method_exists($user, 'hasRole')) {
            return false;
        }

        if ($user instanceof Model && ! $user->exists) {
            return false;
        }

        $cached = self::cachedVerdict($user, $role);

        if ($cached !== null) {
            return $cached;
        }

        $registrar = app(PermissionRegistrar::class);

        if ($user instanceof Model && method_exists($user, 'roles')) {
            $teams = $registrar->teams;
            $registrar->teams = false;

            try {
                $roles = $user->roles();
            } finally {
                $registrar->teams = $teams;
            }

            if ($roles instanceof MorphToMany) {
                if ($teams) {
                    $roles->wherePivotNull($registrar->teamsKey)
                        ->whereNull($roles->getRelated()->qualifyColumn($registrar->teamsKey));
                }

                $verdict = $roles->where($roles->getRelated()->qualifyColumn('name'), $role)->exists();
            } else {
                $verdict = false;
            }
        } else {
            $verdict = $registrar->teams === false && (bool) $user->hasRole($role);
        }

        self::storeVerdict($user, $role, $verdict);

        return $verdict;
    }

    public static function flushGlobalRoleCache(): void
    {
        self::$globalRoleCache = [];
        self::$objectRoleCache = null;
    }

    /**
     * Invalidate the request caches whenever a permission or role assignment
     * is written, so same-request grants/revocations remain visible without
     * re-querying on every subsequent authorization check.
     */
    public static function registerMutationListener(): void
    {
        DB::listen(static function (QueryExecuted $query): void {
            if (self::$globalRoleCache === [] && self::$objectRoleCache === null && ! UserWildcardPermissions::hasCachedEntries()) {
                return;
            }

            $sql = mb_ltrim($query->sql);
            $first = $sql[0] ?? '';

            if (! in_array($first, ['i', 'I', 'u', 'U', 'd', 'D'], true)) {
                return;
            }

            $identifier = '(?:"[^"]+"|`[^`]+`|\[[^\]]+\]|[a-zA-Z0-9_$]+)';

            if (! preg_match('/^(?:insert(?:\s+or\s+ignore|\s+ignore)?\s+into|update|delete\s+from)\s+(' . $identifier . '(?:\s*\.\s*' . $identifier . ')*)/i', $sql, $matches)) {
                return;
            }

            $table = self::unqualifiedTableName($matches[1]);
            $permissionTables = [
                (string) config('permission.table_names.roles', 'roles'),
                (string) config('permission.table_names.permissions', 'permissions'),
                (string) config('permission.table_names.model_has_roles', 'model_has_roles'),
                (string) config('permission.table_names.model_has_permissions', 'model_has_permissions'),
                (string) config('permission.table_names.role_has_permissions', 'role_has_permissions'),
            ];

            foreach ($permissionTables as $permissionTable) {
                $wrappedTable = $query->connection->getQueryGrammar()->wrapTable($permissionTable);

                if ($table !== self::unqualifiedTableName($wrappedTable)) {
                    continue;
                }

                self::flushGlobalRoleCache();
                UserWildcardPermissions::flushCache();

                return;
            }
        });
    }

    private static function unqualifiedTableName(string $table): string
    {
        $segments = explode('.', $table);

        return mb_trim($segments[array_key_last($segments)], " \t\n\r\0\x0B\"`[]");
    }

    private static function cachedVerdict(object $user, string $role): ?bool
    {
        if ($user instanceof Model) {
            $key = self::modelCacheKey($user, $role);

            if ($key === null) {
                return null;
            }

            return array_key_exists($key, self::$globalRoleCache)
                ? self::$globalRoleCache[$key]
                : null;
        }

        $cache = self::$objectRoleCache ??= new WeakMap;
        $roles = $cache[$user] ?? [];

        $key = self::objectCacheKey($role);

        return array_key_exists($key, $roles) ? $roles[$key] : null;
    }

    private static function storeVerdict(object $user, string $role, bool $verdict): void
    {
        if ($user instanceof Model) {
            $key = self::modelCacheKey($user, $role);

            if ($key !== null) {
                self::$globalRoleCache[$key] = $verdict;
            }

            return;
        }

        $cache = self::$objectRoleCache ??= new WeakMap;
        $roles = $cache[$user] ?? [];
        $roles[self::objectCacheKey($role)] = $verdict;
        $cache[$user] = $roles;
    }

    private static function objectCacheKey(string $role): string
    {
        return (app(PermissionRegistrar::class)->teams ? 'scoped:' : 'global:') . $role;
    }

    private static function modelCacheKey(Model $user, string $role): ?string
    {
        $key = $user->getKey();

        if ($key === null || $key === '') {
            return null;
        }

        return json_encode([
            $user->getConnection()->getName(),
            $user->getConnection()->getDatabaseName(),
            $user->getTable(),
            $user->getMorphClass(),
            $key,
            $role,
            app(PermissionRegistrar::class)->teams,
        ], JSON_THROW_ON_ERROR);
    }
}
