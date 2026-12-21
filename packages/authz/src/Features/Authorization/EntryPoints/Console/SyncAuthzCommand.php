<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\EntryPoints\Console;

use AIArmada\Authz\EntryPoints\Console\Concerns\Prohibitable;
use AIArmada\Authz\Features\Authorization\Actions\SyncConfiguredAuthorization;
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use Illuminate\Console\Command;
use Spatie\Permission\PermissionRegistrar;

class SyncAuthzCommand extends Command
{
    use Prohibitable;

    protected $signature = 'authz:sync
        {--flush-cache : Flush permission cache after sync}';

    protected $description = 'Sync roles and permissions from config(authz.sync).';

    public function handle(SyncConfiguredAuthorization $sync): int
    {
        if (! $this->initializeProhibitable()) {
            return self::FAILURE;
        }

        $config = (array) config('authz.sync');
        $permissions = (array) ($config['permissions'] ?? []);

        if (app()->bound(PermissionCatalog::class)) {
            $permissions = array_values(array_unique(array_merge($permissions, app(PermissionCatalog::class)->allPermissionNames())));
        }

        $roles = (array) ($config['roles'] ?? []);
        $guards = $this->validateGuards(array_values(array_filter((array) config('authz.guards', ['web']), 'is_string')));

        if ($guards === []) {
            $this->error('No valid guards configured.');

            return self::FAILURE;
        }

        $errors = $this->validateSyncConfig($permissions, $roles);

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        [$permissionCount, $roleCount] = $sync->execute(array_values(array_filter($permissions, 'is_string')), $roles, $guards);

        if ($this->option('flush-cache')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->info('Permission cache flushed.');
        }

        $this->info("Synced {$permissionCount} permissions and {$roleCount} roles.");

        return self::SUCCESS;
    }

    /**
     * @param  array<array-key, mixed>  $permissions
     * @param  array<array-key, mixed>  $roles
     * @return list<string>
     */
    protected function validateSyncConfig(array $permissions, array $roles): array
    {
        $errors = [];

        foreach ($permissions as $index => $permission) {
            if (! is_string($permission) || $permission === '') {
                $errors[] = "Invalid permission at authz.sync.permissions.{$index}: expected a non-empty string.";
            }
        }

        foreach ($roles as $roleName => $perms) {
            if (! is_string($roleName) || $roleName === '') {
                $errors[] = 'Invalid role name in authz.sync.roles: expected a non-empty string key.';

                continue;
            }

            if (! is_array($perms)) {
                $errors[] = "Invalid permissions for role [{$roleName}]: expected an array of permission names.";

                continue;
            }

            foreach ($perms as $index => $permission) {
                if (! is_string($permission) || $permission === '') {
                    $errors[] = "Invalid permission at authz.sync.roles.{$roleName}.{$index}: expected a non-empty string.";
                }
            }
        }

        return $errors;
    }

    /**
     * @param  list<string>  $guards
     * @return list<string>
     */
    protected function validateGuards(array $guards): array
    {
        $configuredGuards = array_keys((array) config('auth.guards', []));
        $validGuards = [];

        foreach ($guards as $guard) {
            if (in_array($guard, $configuredGuards, true)) {
                $validGuards[] = $guard;
            } else {
                $this->warn("Guard '{$guard}' not configured in auth.guards, skipping.");
            }
        }

        return $validGuards;
    }
}
