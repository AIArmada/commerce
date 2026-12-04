<?php

declare(strict_types=1);

use AIArmada\Rewards\Persistence\RewardUniqueViolation;
use Illuminate\Database\QueryException;

it('recognizes only PostgreSQL unique violations', function (string $state, int $driverCode, string $detail, bool $expected): void {
    $failure = new PDOException($detail);
    $failure->errorInfo = [$state, $driverCode, $detail];

    expect(RewardUniqueViolation::matches(new QueryException('testing', 'insert into rewards values (?)', [], $failure)))->toBe($expected);
})->with([
    ['23505', 7, 'duplicate key value violates unique constraint', true],
    ['23503', 7, 'foreign key violation', false],
    ['23514', 7, 'check constraint violation', false],
    ['23000', 1062, 'duplicate entry', false],
    ['23000', 2067, 'unique constraint failed', false],
    ['23000', 2627, 'unique constraint violation', false],
    ['XX000', 7, 'duplicate key', false],
]);
