<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Support\DuplicateKeyViolation;
use Illuminate\Database\QueryException;

uses(SignalsTestCase::class);

function duplicateViolationException(string $code, ?array $errorInfo): QueryException
{
    $previous = new PDOException('statement failed');
    $previous->errorInfo = $errorInfo;

    $exception = new QueryException('testing', 'insert into probe values (?)', [], $previous);

    $setCode = Closure::bind(function (string $code): void {
        $this->code = $code;
    }, $exception, $exception);
    $setCode($code);

    return $exception;
}

it('detects PostgreSQL unique violations', function (): void {
    expect(DuplicateKeyViolation::is(duplicateViolationException('23505', ['23505', 7, 'duplicate key value violates unique constraint'])))->toBeTrue();
});

it('rejects non-duplicate integrity violations', function (): void {
    expect(DuplicateKeyViolation::is(duplicateViolationException('23514', ['23514', 7, 'check constraint violation'])))->toBeFalse()
        ->and(DuplicateKeyViolation::is(duplicateViolationException('23503', ['23503', 7, 'foreign key constraint violation'])))->toBeFalse()
        ->and(DuplicateKeyViolation::is(duplicateViolationException('HY000', null)))->toBeFalse();
});
