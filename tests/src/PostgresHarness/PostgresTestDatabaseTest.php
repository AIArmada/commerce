<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

it('resets a worker schema without waiting on its stale transaction or disconnecting independent schemas', function (): void {
    $connector = new PostgresConnector;
    $original = PostgresTestDatabase::freshConfiguration();
    $stale = $connector->connect($original);
    $independent = $connector->connect(PostgresTestDatabase::isolatedConfiguration());

    $stale->beginTransaction();

    try {
        $stale->exec('CREATE TABLE schema_reset_probe (id integer)');

        expect($stale->query('SHOW application_name')->fetchColumn())->toBe($original['search_path']);

        $replacement = PostgresTestDatabase::freshConfiguration();
        $connection = $connector->connect($replacement);
        $schemaExists = $connection->prepare('SELECT count(*) FROM pg_namespace WHERE nspname = ?');
        $schemaExists->execute([$original['search_path']]);

        expect($replacement['search_path'])->not->toBe($original['search_path'])
            ->and((int) $schemaExists->fetchColumn())->toBe(0)
            ->and((int) $independent->query('SELECT 1')->fetchColumn())->toBe(1);
    } finally {
        unset($stale, $independent);
    }
});

it('reuses migrated worker scopes after rollback and replaces an invalidated scope', function (): void {
    $connector = new PostgresConnector;
    $firstScope = __FILE__ . ':first';
    $secondScope = __FILE__ . ':second';
    $first = PostgresTestDatabase::workerConfiguration($firstScope);
    $connection = $connector->connect($first);

    expect(RefreshDatabaseState::$migrated)->toBeFalse();

    $connection->exec('CREATE TABLE worker_scope_probe (id integer)');
    $connection->beginTransaction();
    $connection->exec('INSERT INTO worker_scope_probe VALUES (1)');
    $connection->exec('CREATE TABLE rollback_probe (id integer)');
    $connection->rollBack();

    PostgresTestDatabase::recordMigrationState($firstScope, $first['search_path'], true);

    $second = PostgresTestDatabase::workerConfiguration($secondScope);
    $secondConnection = $connector->connect($second);

    expect($second['search_path'])->not->toBe($first['search_path'])
        ->and(RefreshDatabaseState::$migrated)->toBeFalse()
        ->and($secondConnection->query("SELECT to_regclass('worker_scope_probe') IS NULL")->fetchColumn())->toBeTrue();

    $secondConnection->exec('CREATE TABLE second_scope_probe (id integer)');
    PostgresTestDatabase::recordMigrationState($secondScope, $second['search_path'], true);

    $reused = PostgresTestDatabase::workerConfiguration($firstScope);
    $reusedConnection = $connector->connect($reused);

    expect($reused['search_path'])->toBe($first['search_path'])
        ->and(RefreshDatabaseState::$migrated)->toBeTrue()
        ->and((int) $reusedConnection->query('SELECT count(*) FROM worker_scope_probe')->fetchColumn())->toBe(0)
        ->and($reusedConnection->query("SELECT to_regclass('rollback_probe') IS NULL")->fetchColumn())->toBeTrue();

    PostgresTestDatabase::recordMigrationState($firstScope, $first['search_path'], false);
    $replacement = PostgresTestDatabase::workerConfiguration($firstScope);

    expect($replacement['search_path'])->not->toBe($first['search_path'])
        ->and(RefreshDatabaseState::$migrated)->toBeFalse();

    $revisited = PostgresTestDatabase::workerConfiguration($secondScope);

    expect($revisited['search_path'])->toBe($second['search_path'])
        ->and(RefreshDatabaseState::$migrated)->toBeTrue()
        ->and((int) $secondConnection->query('SELECT count(*) FROM second_scope_probe')->fetchColumn())->toBe(0);
});
