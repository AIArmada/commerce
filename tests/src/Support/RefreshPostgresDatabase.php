<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Support;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

use function Orchestra\Testbench\laravel_or_fail;
use function Orchestra\Testbench\load_migration_paths;

trait RefreshPostgresDatabase
{
    use RefreshDatabase;

    protected function setUpDatabaseRequirements(Closure $callback): void
    {
        parent::setUpDatabaseRequirements(function () use ($callback): void {
            $app = laravel_or_fail($this->app);
            $schema = (string) $app['config']->get('database.connections.testing.search_path');
            $databaseReady = false;

            $this->beforeApplicationDestroyed(function () use ($app, $schema, &$databaseReady): void {
                PostgresTestDatabase::recordMigrationState(
                    static::class,
                    $schema,
                    $databaseReady
                        && $this->callbackException === null
                        && RefreshDatabaseState::$migrated
                        && $app['config']->get('database.default') === 'testing',
                );
            });

            $callback();
            $databaseReady = true;
        });
    }

    protected function defineDatabaseMigrationsAfterDatabaseRefreshed(): void
    {
        if (! RefreshDatabaseState::$migrated) {
            $this->setUpDatabase();
        }
    }

    /**
     * @param  array<int|string, mixed>|string  $paths
     */
    protected function loadMigrationsFrom(array|string $paths): void
    {
        if (is_string($paths) || array_is_list($paths)) {
            load_migration_paths(laravel_or_fail($this->app), $paths);

            return;
        }

        parent::loadMigrationsFrom($paths);
    }

    protected function setUpDatabase(): void {}
}
