<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;

final class PostgresOrderSplitEnvironment
{
    public const string ORDER_CONNECTION = 'pr43_orders';

    public const string CHILD_CONNECTION = 'pr43_child';

    private string $originalDefaultConnection;

    private ?string $originalOrdersConnection = null;

    private ?string $originalOrdersJsonType = null;

    private ?string $originalEventsJsonType = null;

    private ?string $originalTicketingJsonType = null;

    private mixed $originalEventsOwner = null;

    private mixed $originalTicketingOwner = null;

    private mixed $originalOrdersOwner = null;

    /**
     * @param  list<string>  $childMigrationPaths
     */
    private function __construct(
        private readonly string $orderDatabase,
        private readonly string $childDatabase,
        private readonly array $connectionConfig,
        array $childMigrationPaths,
    ) {
        $this->originalDefaultConnection = DB::getDefaultConnection();
        $this->originalOrdersConnection = config('orders.database.connection');
        $this->originalOrdersJsonType = config('orders.database.json_column_type');
        $this->originalEventsJsonType = config('events.database.json_column_type');
        $this->originalTicketingJsonType = config('ticketing.database.json_column_type');
        $this->originalEventsOwner = config('events.features.owner.enabled');
        $this->originalTicketingOwner = config('ticketing.owner.enabled');
        $this->originalOrdersOwner = config('orders.owner.enabled');

        try {
            $this->configure();

            $this->migrate(self::ORDER_CONNECTION, dirname(__DIR__, 3) . '/packages/orders/database/migrations');

            foreach ($childMigrationPaths as $path) {
                $this->migrate(self::CHILD_CONNECTION, $path);
            }
        } catch (Throwable $exception) {
            $this->tearDown();

            throw $exception;
        }
    }

    /**
     * @param  list<string>  $childMigrationPaths
     */
    public static function boot(string $suffix, array $childMigrationPaths): self
    {
        if (getenv('ORDERS_POSTGRES_FULFILLMENT_CONCURRENCY') !== 'true') {
            throw new RuntimeException('Set ORDERS_POSTGRES_FULFILLMENT_CONCURRENCY=true with PostgreSQL DB_* settings.');
        }

        $base = self::baseConfig();
        $suffix = mb_strtolower((string) preg_replace('/[^a-z0-9]+/', '_', $suffix));
        $token = mb_substr($suffix . '_' . getmypid() . '_' . bin2hex(random_bytes(3)), 0, 30);
        $orderDatabase = 'pr43_orders_' . $token;
        $childDatabase = 'pr43_child_' . $token;

        self::assertDatabaseName($orderDatabase);
        self::assertDatabaseName($childDatabase);
        self::createDatabase($base, $orderDatabase);
        self::createDatabase($base, $childDatabase);

        return new self(
            orderDatabase: $orderDatabase,
            childDatabase: $childDatabase,
            connectionConfig: $base,
            childMigrationPaths: $childMigrationPaths,
        );
    }

    public static function skipUnlessEnabled(): bool
    {
        return getenv('ORDERS_POSTGRES_FULFILLMENT_CONCURRENCY') === 'true';
    }

    /**
     * @return array<string, mixed>
     */
    public static function connectionConfigFor(string $database): array
    {
        $config = self::baseConfig();
        $config['database'] = $database;

        return $config;
    }

    public function orderConnectionName(): string
    {
        return self::ORDER_CONNECTION;
    }

    public function childConnectionName(): string
    {
        return self::CHILD_CONNECTION;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    public function workerArguments(): array
    {
        $config = $this->connectionConfig;
        $host = (string) ($config['host'] ?? '127.0.0.1');
        $port = (string) ($config['port'] ?? '5432');
        $dsn = 'pgsql:host=' . $host . ';port=' . $port . ';dbname=' . $this->orderDatabase;

        return [
            $dsn,
            (string) ($config['username'] ?? ''),
            (string) ($config['password'] ?? ''),
        ];
    }

    public function tearDown(): void
    {
        DB::setDefaultConnection($this->originalDefaultConnection);
        DB::purge(self::ORDER_CONNECTION);
        DB::purge(self::CHILD_CONNECTION);

        config([
            'orders.database.connection' => $this->originalOrdersConnection,
            'orders.database.json_column_type' => $this->originalOrdersJsonType,
            'events.database.json_column_type' => $this->originalEventsJsonType,
            'ticketing.database.json_column_type' => $this->originalTicketingJsonType,
            'events.features.owner.enabled' => $this->originalEventsOwner,
            'ticketing.owner.enabled' => $this->originalTicketingOwner,
            'orders.owner.enabled' => $this->originalOrdersOwner,
        ]);

        $base = self::baseConfig();
        self::dropDatabase($base, $this->orderDatabase);
        self::dropDatabase($base, $this->childDatabase);
    }

    private function configure(): void
    {
        $child = self::connectionConfigFor($this->childDatabase);
        $order = self::connectionConfigFor($this->orderDatabase);

        config([
            'database.connections.' . self::ORDER_CONNECTION => $order,
            'database.connections.' . self::CHILD_CONNECTION => $child,
            'orders.database.connection' => self::ORDER_CONNECTION,
            'orders.database.json_column_type' => 'jsonb',
            'events.database.json_column_type' => 'jsonb',
            'ticketing.database.json_column_type' => 'jsonb',
            'events.features.owner.enabled' => false,
            'ticketing.owner.enabled' => false,
            'orders.owner.enabled' => false,
        ]);

        DB::purge(self::ORDER_CONNECTION);
        DB::purge(self::CHILD_CONNECTION);
        DB::setDefaultConnection(self::CHILD_CONNECTION);
    }

    public function migratePath(string $connection, string $path): void
    {
        $this->migrate($connection, $path);
    }

    private function migrate(string $connection, string $path): void
    {
        $exitCode = Artisan::call('migrate', [
            '--database' => $connection,
            '--path' => $path,
            '--realpath' => true,
            '--force' => true,
        ]);

        if ($exitCode !== 0) {
            throw new RuntimeException('Unable to migrate the isolated PostgreSQL test database.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function baseConfig(): array
    {
        return [
            'driver' => 'pgsql',
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => getenv('DB_PORT') ?: '5432',
            'database' => getenv('DB_DATABASE') ?: 'commerce_test',
            'username' => getenv('DB_USERNAME') ?: 'postgres',
            'password' => getenv('DB_PASSWORD') ?: '',
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function createDatabase(array $config, string $database): void
    {
        $pdo = self::basePdo($config);
        $pdo->exec('DROP DATABASE IF EXISTS "' . $database . '" WITH (FORCE)');
        $pdo->exec('CREATE DATABASE "' . $database . '"');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function dropDatabase(array $config, string $database): void
    {
        try {
            $pdo = self::basePdo($config);
            $pdo->exec('DROP DATABASE IF EXISTS "' . $database . '" WITH (FORCE)');
        } catch (Throwable) {
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function basePdo(array $config): PDO
    {
        $host = (string) ($config['host'] ?? '127.0.0.1');
        $port = (string) ($config['port'] ?? '5432');
        $database = (string) ($config['database'] ?? 'postgres');
        $dsn = 'pgsql:host=' . $host . ';port=' . $port . ';dbname=' . $database;

        return new PDO($dsn, (string) ($config['username'] ?? ''), (string) ($config['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    private static function assertDatabaseName(string $database): void
    {
        if (preg_match('/^pr43_(orders|child)_[a-z0-9_]{1,40}$/', $database) !== 1) {
            throw new RuntimeException('Refusing a database outside the isolated PR 43 namespace.');
        }
    }
}
