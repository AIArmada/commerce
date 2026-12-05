<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use Illuminate\Database\Connectors\PostgresConnector;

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
