<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Support;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use PDOException;

use function Orchestra\Testbench\laravel_or_fail;
use function Orchestra\Testbench\load_migration_paths;

trait RefreshPostgresDatabase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    protected function postgresConfiguration(): array
    {
        return PostgresTestDatabase::workerConfiguration(static::class);
    }

    protected function setUpDatabaseRequirements(Closure $callback): void
    {
        parent::setUpDatabaseRequirements(function () use ($callback): void {
            $app = laravel_or_fail($this->app);
            $schema = (string) $app['config']->get('database.connections.testing.search_path');
            if (! PostgresTestDatabase::ownsWorkerSchema(static::class, $schema)) {
                $callback();

                return;
            }

            $databaseReady = false;
            $transactionIntact = false;

            $this->beforeApplicationDestroyed(function () use ($app, $schema, &$databaseReady, &$transactionIntact): void {
                PostgresTestDatabase::recordMigrationState(
                    static::class,
                    $schema,
                    $databaseReady
                        && $transactionIntact
                        && $this->callbackException === null
                        && RefreshDatabaseState::$migrated
                        && $app['config']->get('database.default') === 'testing'
                        && in_array('testing', $this->connectionsToTransact(), true),
                );
            });

            $callback();
            $databaseReady = true;

            if (in_array('testing', $this->connectionsToTransact(), true)) {
                $connection = $app['db']->connection('testing');
                $pdo = $connection->getPdo();
                if (! $pdo->inTransaction()) {
                    return;
                }

                $transaction = $pdo->query('SELECT pg_current_xact_id()')->fetchColumn();

                $this->beforeApplicationDestroyed(function () use ($app, $connection, $pdo, $transaction, &$transactionIntact): void {
                    if ($app['db']->connection('testing') !== $connection || $connection->getPdo() !== $pdo || ! $pdo->inTransaction()) {
                        return;
                    }

                    try {
                        $transactionIntact = $pdo->query('SELECT pg_current_xact_id_if_assigned()')->fetchColumn() === $transaction;
                    } catch (PDOException) {
                        $transactionIntact = false;
                    }
                });
            }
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
    protected function loadMigrationsFrom(array | string $paths): void
    {
        if (is_string($paths) || array_is_list($paths)) {
            load_migration_paths(laravel_or_fail($this->app), $paths);

            return;
        }

        parent::loadMigrationsFrom($paths);
    }

    protected function setUpDatabase(): void {}
}
