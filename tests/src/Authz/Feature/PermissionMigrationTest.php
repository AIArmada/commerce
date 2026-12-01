<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Authz\Feature;

use AIArmada\Authz\AuthzServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use PDO;
use PDOException;
use RuntimeException;
use Spatie\Permission\PermissionServiceProvider;

final class PermissionMigrationTest extends TestCase
{
    private ?PDO $postgres = null;

    private ?string $schema = null;

    protected function getPackageProviders($app): array
    {
        return [
            PermissionServiceProvider::class,
            AuthzServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'cache.default' => 'database',
            'cache.stores.database' => [
                'driver' => 'database',
                'table' => 'cache',
                'connection' => null,
            ],
            'permission.cache.store' => 'default',
        ]);

        if (env('DB_CONNECTION') === 'pgsql') {
            $host = (string) env('DB_HOST', '127.0.0.1');
            $port = (string) env('DB_PORT', '5432');
            $database = (string) env('DB_DATABASE', 'commerce_test');
            $username = (string) env('DB_USERNAME', 'postgres');
            $password = (string) env('DB_PASSWORD', '');

            try {
                $this->postgres = new PDO(
                    "pgsql:host={$host};port={$port};dbname={$database}",
                    $username,
                    $password,
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
                );
            } catch (PDOException $exception) {
                if (env('CI')) {
                    throw $exception;
                }

                $this->postgres = null;
            }

            if ($this->postgres !== null) {
                $schema = 'authz_mig_' . bin2hex(random_bytes(12));
                $this->postgres->exec('CREATE SCHEMA "' . $schema . '"');
                $this->schema = $schema;

                $app['config']->set([
                    'database.default' => 'authz_migration_pgsql',
                    'database.connections.authz_migration_pgsql' => [
                        'driver' => 'pgsql',
                        'host' => $host,
                        'port' => $port,
                        'database' => $database,
                        'username' => $username,
                        'password' => $password,
                        'charset' => 'utf8',
                        'prefix' => '',
                        'search_path' => $schema,
                    ],
                ]);

                return;
            }
        }

        $app['config']->set([
            'database.default' => 'authz_migration_sqlite',
            'database.connections.authz_migration_sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->postgres !== null && $this->schema !== null) {
                DB::purge('authz_migration_pgsql');
                $this->postgres->exec('DROP SCHEMA IF EXISTS "' . $this->schema . '" CASCADE');
            }
        } finally {
            $this->postgres = null;
            $this->schema = null;

            parent::tearDown();
        }
    }

    public function test_permission_migration_succeeds_with_database_cache_before_cache_table_exists(): void
    {
        $this->assertSame('database', config('cache.default'));
        $this->assertSame('default', config('permission.cache.store'));
        $this->assertNotEmpty(config('permission.cache.key'));
        $this->assertFalse(Schema::hasTable('cache'));

        $this->artisan('migrate', [
            '--realpath' => true,
            '--path' => dirname(__DIR__, 4) . '/packages/authz/database/migrations',
            '--no-interaction' => true,
        ])->assertSuccessful();

        $this->assertFalse(Schema::hasTable('cache'));

        foreach ([
            'authz_scopes',
            'permissions',
            'roles',
            'model_has_permissions',
            'model_has_roles',
            'role_has_permissions',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing table: {$table}");
        }

        $this->assertSame([
            '2000_02_01_000001_create_authz_scopes_table',
            '2000_02_01_000002_create_authz_permission_tables',
        ], DB::table('migrations')->orderBy('migration')->pluck('migration')->all());
    }

    public function test_rollback_before_cache_table_exists_preserves_original_exception(): void
    {
        $this->assertFalse(Schema::hasTable('cache'));
        $failure = new RuntimeException('Original migration failure');

        try {
            DB::transaction(static function () use ($failure): never {
                throw $failure;
            });

            $this->fail('Expected the transaction to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(Schema::hasTable('cache'));
    }

    public function test_nested_rollback_before_cache_table_exists_preserves_outer_transaction(): void
    {
        DB::transaction(function (): void {
            $failure = new RuntimeException('Original nested failure');

            try {
                DB::transaction(static function () use ($failure): never {
                    throw $failure;
                });

                $this->fail('Expected the nested transaction to fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertSame(1, DB::transactionLevel());
            $this->assertFalse(Schema::hasTable('cache'));
        });
    }

    public function test_rollback_invalidates_existing_shared_permission_cache(): void
    {
        Schema::create('cache', static function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->text('value');
            $table->integer('expiration');
        });

        $key = config('permission.cache.key');
        Cache::put($key, 'stale-permissions', 60);

        $this->assertTrue(Cache::has($key));

        DB::beginTransaction();
        DB::rollBack();

        $this->assertFalse(Cache::has($key));
    }

    public function test_nested_rollback_with_broken_cache_table_preserves_outer_transaction(): void
    {
        Schema::create('cache', static function (Blueprint $table): void {
            $table->string('invalid_key')->primary();
        });

        DB::transaction(function (): void {
            $failure = new RuntimeException('Original nested failure');

            try {
                DB::transaction(static function () use ($failure): never {
                    throw $failure;
                });

                $this->fail('Expected the nested transaction to fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertSame(1, DB::transactionLevel());
            $this->assertTrue(Schema::hasTable('cache'));
        });
    }
}
