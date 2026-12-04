<?php

declare(strict_types=1);

use AIArmada\Rewards\Support\RewardDeadlock;
use Illuminate\Database\QueryException;

it('retries PostgreSQL deadlocks and serialization failures only', function (string $state, bool $expected): void {
    $failure = new PDOException('database operation failed');
    $failure->errorInfo = [$state, 7, 'database operation failed'];

    expect(RewardDeadlock::matches(new QueryException('testing', 'update rewards set status = ?', [], $failure)))->toBe($expected);
})->with([
    ['40P01', true],
    ['40001', true],
    ['23505', false],
    ['23503', false],
    ['55P03', false],
]);
