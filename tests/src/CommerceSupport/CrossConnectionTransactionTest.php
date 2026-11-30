<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\CrossConnectionTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * @return array{0: Connection, 1: Connection, 2: string, 3: string}
 */
function crossConnectionDatabases(): array
{
    $token = bin2hex(random_bytes(6));
    $lockPath = sys_get_temp_dir() . '/commerce-cross-lock-' . $token . '.sqlite';
    $childPath = sys_get_temp_dir() . '/commerce-cross-child-' . $token . '.sqlite';

    touch($lockPath);
    touch($childPath);

    config([
        'database.connections.cross_lock' => [
            'driver' => 'sqlite',
            'database' => $lockPath,
            'prefix' => '',
        ],
        'database.connections.cross_child' => [
            'driver' => 'sqlite',
            'database' => $childPath,
            'prefix' => '',
        ],
    ]);

    DB::purge('cross_lock');
    DB::purge('cross_child');

    $lock = DB::connection('cross_lock');
    $child = DB::connection('cross_child');

    $lock->getSchemaBuilder()->create('locks', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    $lock->table('locks')->insert(['id' => 1, 'name' => 'order']);

    $child->getSchemaBuilder()->create('children', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    return [$lock, $child, $lockPath, $childPath];
}

function crossConnectionTeardown(Connection $lock, Connection $child, string $lockPath, string $childPath): void
{
    DB::purge('cross_lock');
    DB::purge('cross_child');

    @unlink($lockPath);
    @unlink($childPath);
}

it('commits child writes before releasing the lock and flushes callbacks afterwards', function (): void {
    [$lock, $child, $lockPath, $childPath] = crossConnectionDatabases();

    try {
        $observed = [];

        $result = (new CrossConnectionTransaction)->run($lock, $child, function () use ($lock, $child, &$observed): string {
            $lock->table('locks')->where('id', 1)->lockForUpdate()->first();

            $child->table('children')->insert(['name' => 'committed']);

            $child->afterCommit(function () use ($lock, $child, &$observed): void {
                $observed[] = [
                    'lock_level' => $lock->transactionLevel(),
                    'child_level' => $child->transactionLevel(),
                    'children' => $child->table('children')->count(),
                ];
            });

            return 'result';
        });

        expect($result)->toBe('result')
            ->and($observed)->toBe([[
                'lock_level' => 0,
                'child_level' => 0,
                'children' => 1,
            ]])
            ->and($lock->transactionLevel())->toBe(0)
            ->and($child->transactionLevel())->toBe(0);
    } finally {
        crossConnectionTeardown($lock, $child, $lockPath, $childPath);
    }
});

it('rolls back the child and flushes rollback callbacks after releasing the lock', function (): void {
    [$lock, $child, $lockPath, $childPath] = crossConnectionDatabases();

    try {
        $observed = [];

        $run = function () use ($lock, $child, &$observed): void {
            (new CrossConnectionTransaction)->run($lock, $child, function () use ($lock, $child, &$observed): void {
                $lock->table('locks')->where('id', 1)->lockForUpdate()->first();

                $child->table('children')->insert(['name' => 'rolled back']);

                $child->afterRollBack(function () use ($lock, &$observed): void {
                    $observed[] = $lock->transactionLevel();
                });

                throw new RuntimeException('child failure');
            });
        };

        expect($run)->toThrow(RuntimeException::class, 'child failure');

        expect($child->table('children')->count())->toBe(0)
            ->and($observed)->toBe([0])
            ->and($lock->transactionLevel())->toBe(0)
            ->and($child->transactionLevel())->toBe(0);
    } finally {
        crossConnectionTeardown($lock, $child, $lockPath, $childPath);
    }
});

it('fails closed when either connection already has an outer transaction', function (): void {
    [$lock, $child, $lockPath, $childPath] = crossConnectionDatabases();

    try {
        $lock->beginTransaction();

        try {
            expect(fn (): mixed => (new CrossConnectionTransaction)->run(
                $lock,
                $child,
                static fn (): string => 'unreachable',
            ))->toThrow(LogicException::class, 'must start outside an existing transaction');
        } finally {
            $lock->rollBack();
        }

        $child->beginTransaction();

        try {
            expect(fn (): mixed => (new CrossConnectionTransaction)->run(
                $lock,
                $child,
                static fn (): string => 'unreachable',
            ))->toThrow(LogicException::class, 'must start outside an existing transaction');
        } finally {
            $child->rollBack();
        }
    } finally {
        crossConnectionTeardown($lock, $child, $lockPath, $childPath);
    }
});

it('preserves a legitimate null result from committed cross-connection work', function (): void {
    [$lock, $child, $lockPath, $childPath] = crossConnectionDatabases();

    try {
        $result = (new CrossConnectionTransaction)->run($lock, $child, function () use ($child): null {
            $child->table('children')->insert(['name' => 'nullable result']);

            return null;
        });

        expect($result)->toBeNull()
            ->and($child->table('children')->count())->toBe(1)
            ->and($lock->transactionLevel())->toBe(0)
            ->and($child->transactionLevel())->toBe(0);
    } finally {
        crossConnectionTeardown($lock, $child, $lockPath, $childPath);
    }
});
