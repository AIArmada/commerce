<?php

declare(strict_types=1);

namespace AIArmada\Membership\Persistence;

use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

final readonly class MembershipUniqueViolation
{
    public static function matches(QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        return (string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23505';
    }

    public static function detail(QueryException $exception): string
    {
        $errorInfo = is_array($exception->errorInfo) ? ($exception->errorInfo[2] ?? null) : null;

        return mb_strtolower((string) ($errorInfo ?? $exception->getPrevious()?->getMessage() ?? $exception->getMessage()));
    }
}
