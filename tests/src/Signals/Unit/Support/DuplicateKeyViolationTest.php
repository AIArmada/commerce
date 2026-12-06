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

it('recognizes only PostgreSQL unique violations', function (string $code, ?array $errorInfo, bool $expected): void {
    expect(DuplicateKeyViolation::is(duplicateViolationException($code, $errorInfo)))->toBe($expected);
})->with([
    ['23505', ['23505', 7, 'duplicate key value violates unique constraint'], true],
    ['23514', ['23514', 7, 'check constraint violation'], false],
    ['23503', ['23503', 7, 'foreign key constraint violation'], false],
    ['HY000', null, false],
]);
