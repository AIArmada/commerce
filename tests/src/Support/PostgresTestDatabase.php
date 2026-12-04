<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Support;

use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use PDO;
use RuntimeException;

final class PostgresTestDatabase
{
    private static ?string $schema = null;

    private static ?int $processId = null;

    /**
     * @return array<string, mixed>
     */
    public static function freshConfiguration(): array
    {
        $configuration = self::configuration();
        $processId = getmypid();

        if ($processId === false) {
            throw new RuntimeException('Cannot identify the PostgreSQL test worker.');
        }

        $connection = (new PostgresConnector)->connect($configuration);

        if (self::$processId === $processId && self::$schema !== null) {
            self::dropSchema($connection, self::$schema);
        } else {
            self::assertServerVersion($connection);

            register_shutdown_function(static function () use ($configuration, $processId): void {
                if (getmypid() === $processId && self::$schema !== null) {
                    self::dropSchema((new PostgresConnector)->connect($configuration), self::$schema);
                }
            });
        }

        $schema = 'commerce_test_' . bin2hex(random_bytes(12));
        $connection->exec(sprintf('CREATE SCHEMA "%s"', $schema));
        self::$schema = $schema;
        self::$processId = $processId;

        $_SERVER['LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] = true;
        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$lazilyRefreshed = false;

        $configuration['search_path'] = $schema;
        $configuration['server_options'] = ['application_name' => $schema];

        return $configuration;
    }

    /**
     * @return array<string, mixed>
     */
    public static function isolatedConfiguration(): array
    {
        $configuration = self::configuration();
        $schema = 'commerce_test_' . bin2hex(random_bytes(12));
        $processId = getmypid();
        $connection = (new PostgresConnector)->connect($configuration);
        self::assertServerVersion($connection);
        $connection->exec(sprintf('CREATE SCHEMA "%s"', $schema));

        register_shutdown_function(static function () use ($configuration, $schema, $processId): void {
            if (getmypid() === $processId) {
                self::dropSchema((new PostgresConnector)->connect($configuration), $schema);
            }
        });

        $configuration['search_path'] = $schema;
        $configuration['server_options'] = ['application_name' => $schema];

        return $configuration;
    }

    /**
     * @return array<string, mixed>
     */
    public static function configuration(): array
    {
        $database = (string) env('DB_DATABASE', 'commerce_test');

        if (preg_match('/^commerce_test(?:_[a-z0-9_]+)?$/D', $database) !== 1) {
            throw new RuntimeException('PostgreSQL tests require a disposable commerce_test database.');
        }

        return [
            'driver' => 'pgsql',
            'host' => (string) env('DB_HOST', '127.0.0.1'),
            'port' => (string) env('DB_PORT', '5432'),
            'database' => $database,
            'username' => (string) env('DB_USERNAME', 'postgres'),
            'password' => (string) env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'pg_temp',
            'sslmode' => 'prefer',
            'timezone' => 'UTC',
        ];
    }

    private static function dropSchema(PDO $connection, string $schema): void
    {
        $connection->exec("SET lock_timeout = '10s'");
        $connection->exec("SET statement_timeout = '30s'");
        $statement = $connection->prepare(
            "SELECT pg_terminate_backend(pid, 5000) FROM pg_stat_activity WHERE datname = current_database() AND usename = current_user AND backend_type = 'client backend' AND application_name = ? AND pid <> pg_backend_pid()",
        );
        $statement->execute([$schema]);
        $statement->closeCursor();

        $connection->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $schema));
    }

    private static function assertServerVersion(PDO $connection): void
    {
        if (! str_starts_with((string) $connection->getAttribute(PDO::ATTR_SERVER_VERSION), '19.')) {
            throw new RuntimeException('Commerce tests require PostgreSQL 19.');
        }
    }
}
