<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals;

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\FixtureConsentTokenResolver;
use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\SupportServiceProvider as CommerceSupportServiceProvider;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExportArtifact;
use AIArmada\Signals\SignalsServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase as Orchestra;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Opt-in PostgreSQL integration base case for Signals concurrency tests.
 *
 * Set `SIGNALS_ENGINE_PGSQL_DATABASE` to a disposable `sigeng_` database;
 * host, port, user, and password can be set with `_HOST`, `_PORT`,
 * `_USER`, and `_PASSWORD` variables. Tests skip when no database is configured.
 */
abstract class SignalsEngineTestCase extends Orchestra
{
    protected string $engineDriver = 'pgsql';

    protected string $engineConnection = 'engine_pgsql';

    protected string $engineSecondConnection = 'engine_pgsql_b';

    protected ?User $engineOwner = null;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/signals/database/migrations');
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('app.env', 'testing');
        $app['config']->set('app.timezone', 'UTC');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', PostgresTestDatabase::freshConfiguration());

        $params = $this->engineParams();
        $connection = $this->engineConnectionConfig($params);
        $app['config']->set('database.connections.' . $this->engineConnection, $connection);
        $app['config']->set('database.connections.' . $this->engineSecondConnection, $connection);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('signals.owner.enabled', true);
        $app['config']->set('signals.owner.include_global', false);
        $app['config']->set('signals.owner.auto_assign_on_create', true);
        $app['config']->set('signals.integrations.browser.enabled', true);
        $app['config']->set('signals.integrations.browser.auto_register_middleware', true);
        $app['config']->set('signals.integrations.browser.middleware_group', 'web');
        $app['config']->set('signals.integrations.browser.auto_inject', false);
    }

    protected function getPackageProviders($app): array
    {
        return [CommerceSupportServiceProvider::class, SignalsServiceProvider::class];
    }

    /** Select the isolated PostgreSQL engine; call first in each engine test. */
    protected function useEngine(): void
    {
        $params = $this->engineParams();
        if ($params['database'] === '') {
            throw new RuntimeException('Signals PostgreSQL engine unverified: set SIGNALS_ENGINE_PGSQL_DATABASE to a disposable sigeng_ database.');
        }

        $this->assertDisposableEngineDatabase($params['database']);
        config()->set('database.default', $this->engineConnection);
        DB::purge($this->engineConnection);
        DB::purge($this->engineSecondConnection);
        $this->provisionEngineDatabase($params);
        $this->migrateEngineOnce($params);

        $owner = User::query()->create([
            'name' => 'Engine Owner',
            'email' => 'sigeng-' . Str::lower(Str::random(12)) . '@example.com',
            'password' => 'secret',
        ]);
        $this->engineOwner = $owner;
        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
        app()->singleton(ConsentTokenResolver::class, FixtureConsentTokenResolver::class);
    }

    public function engineProperty(string $prefix): TrackedProperty
    {
        $property = TrackedProperty::query()->create([
            'name' => $prefix,
            'slug' => Str::slug($prefix) . '-pgsql-' . Str::lower(Str::random(8)),
            'type' => 'website',
            'currency' => 'MYR',
            'timezone' => 'UTC',
            'is_active' => true,
        ]);
        app(ConsentTokenResolver::class)->resolve($property->id, []);

        return $property;
    }

    /** @return array{version: string, isolation: string} */
    protected function engineVersionAndIsolation(): array
    {
        $version = (string) (DB::selectOne('select version() as v')->v ?? '');
        $isolation = (string) (DB::selectOne('show transaction_isolation')->transaction_isolation ?? '');

        return ['version' => $version, 'isolation' => $isolation];
    }

    /** Deliberately configure session isolation on both PostgreSQL connections. */
    protected function setEngineSessionIsolation(string $level): void
    {
        if (! in_array($level, ['REPEATABLE READ', 'READ COMMITTED'], true)) {
            $this->fail('Unsupported PostgreSQL isolation [' . $level . '].');
        }

        foreach ([$this->engineConnection, $this->engineSecondConnection] as $connection) {
            DB::connection($connection)->statement('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL ' . $level);
        }
    }

    protected function assertDisposableEngineDatabase(string $database): void
    {
        if (! preg_match('/^sigeng_[A-Za-z0-9_]{1,41}$/', $database)) {
            $this->fail('Refusing engine work on a non-disposable database name: only sigeng_-prefixed names are allowed.');
        }
    }

    /** @param array{host: string, port: string, user: string, password: string, database: string} $params @return array<string, mixed> */
    private function engineConnectionConfig(array $params): array
    {
        return [
            'driver' => 'pgsql',
            'host' => $params['host'],
            'port' => $params['port'],
            'database' => $params['database'] !== '' ? $params['database'] : 'postgres',
            'username' => $params['user'],
            'password' => $params['password'],
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
            'timezone' => 'UTC',
        ];
    }

    /** @return array{host: string, port: string, user: string, password: string, database: string} */
    private function engineParams(): array
    {
        $prefix = 'SIGNALS_ENGINE_PGSQL';
        $read = static fn (string $key, string $default): string => (string) ($_SERVER[$prefix . '_' . $key] ?? getenv($prefix . '_' . $key) ?: $default);

        return [
            'host' => $read('HOST', '127.0.0.1'),
            'port' => $read('PORT', '45432'),
            'user' => $read('USER', 'share_rewards_test'),
            'password' => $read('PASSWORD', ''),
            'database' => mb_trim($read('DATABASE', '')),
        ];
    }

    /** @param array{host: string, port: string, user: string, password: string, database: string} $params */
    private function provisionEngineDatabase(array $params): void
    {
        $database = $params['database'];
        $this->assertDisposableEngineDatabase($database);
        $pdo = new PDO(
            'pgsql:host=' . $params['host'] . ';port=' . $params['port'] . ';dbname=postgres',
            $params['user'],
            $params['password'],
        );
        $exists = $pdo->query("SELECT 1 FROM pg_database WHERE datname = '" . str_replace("'", "''", $database) . "'")->fetchColumn();

        if ($exists === false) {
            try {
                $pdo->exec('CREATE DATABASE "' . str_replace('"', '""', $database) . '"');
            } catch (PDOException $exception) {
                $sqlState = (string) ($exception->errorInfo[0] ?? '');
                if ($sqlState !== '42P04' && $sqlState !== '23505') {
                    throw $exception;
                }
            }
        }
    }

    /** @param array{host: string, port: string, user: string, password: string, database: string} $params */
    private function migrateEngineOnce(array $params): void
    {
        $lockPath = sys_get_temp_dir() . '/sigeng-migrate-' . $params['database'] . '.lock';
        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Could not open PostgreSQL engine migration lock.');
        }

        try {
            flock($lock, LOCK_EX);
            $eventsTable = (new SignalEvent)->getTable();
            if (! Schema::connection($this->engineConnection)->hasTable((new SignalProjectionWork)->getTable())
                || ! Schema::connection($this->engineConnection)->hasTable((new SignalDailyActor)->getTable())
                || ! Schema::connection($this->engineConnection)->hasTable((new SignalHourlyActor)->getTable())
                || ! Schema::connection($this->engineConnection)->hasColumn((new SignalProjectionWork)->getTable(), 'work_kind')
                || ! Schema::connection($this->engineConnection)->hasColumn((new SignalProjectionWork)->getTable(), 'shard_id')
                || ! Schema::connection($this->engineConnection)->hasTable((new SignalReportExportArtifact)->getTable())
                || ! Schema::connection($this->engineConnection)->hasColumn((new SignalReportExportArtifact)->getTable(), 'write_started_at')
                || ! Schema::connection($this->engineConnection)->hasColumn((new SignalReportExportArtifact)->getTable(), 'writer_terminated_at')
                || ! Schema::connection($this->engineConnection)->hasTable((new SignalInbox)->getTable())
                || ! Schema::connection($this->engineConnection)->hasTable((new SignalConsent)->getTable())
                || ! Schema::connection($this->engineConnection)->hasIndex((new SignalIdentity)->getTable(), 'signal_identity_consent_anon_unique')
                || ! Schema::connection($this->engineConnection)->hasColumn((new SignalIdentity)->getTable(), 'anonymous_aliases')
                || ! Schema::connection($this->engineConnection)->hasColumn($eventsTable, 'consent_id')
                || ! Schema::connection($this->engineConnection)->hasColumn((new TrackedProperty)->getTable(), 'raw_pruned_before')
                || ! Schema::connection($this->engineConnection)->hasTable('activity_log')) {
                $this->artisan('migrate:fresh', [
                    '--database' => $this->engineConnection,
                ])->assertSuccessful();
            }
            if (! Schema::connection($this->engineConnection)->hasTable('users')) {
                Schema::connection($this->engineConnection)->create('users', function (Blueprint $table): void {
                    $table->uuid('id')->primary();
                    $table->string('name');
                    $table->string('email')->unique();
                    $table->string('password');
                    $table->timestamps();
                });
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
