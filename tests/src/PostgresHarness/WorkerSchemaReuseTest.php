<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(TestCase::class);

final class WorkerSchemaReuseProbe
{
    public static ?string $schema = null;

    public static ?string $usersTableOid = null;
}

it('retains the migrated fixture schema and rolls back rows and DDL between tests', function (string $attempt): void {
    $schema = (string) DB::connection()->getConfig('search_path');
    $usersTableOid = (string) DB::selectOne("SELECT 'users'::regclass::oid AS oid")->oid;

    WorkerSchemaReuseProbe::$schema ??= $schema;
    WorkerSchemaReuseProbe::$usersTableOid ??= $usersTableOid;

    expect($schema)->toBe(WorkerSchemaReuseProbe::$schema)
        ->and($usersTableOid)->toBe(WorkerSchemaReuseProbe::$usersTableOid)
        ->and(DB::connection()->transactionLevel())->toBe(1)
        ->and(User::query()->where('email', 'default-owner@example.com')->count())->toBe(1)
        ->and(User::query()->where('email', 'schema-reuse-probe@example.com')->exists())->toBeFalse()
        ->and(Schema::hasTable('schema_reuse_rollback_probe'))->toBeFalse();

    User::query()->create([
        'name' => $attempt,
        'email' => 'schema-reuse-probe@example.com',
        'password' => 'secret',
    ]);

    Schema::create('schema_reuse_rollback_probe', function (Blueprint $table): void {
        $table->id();
    });
})->with(['first', 'second']);
