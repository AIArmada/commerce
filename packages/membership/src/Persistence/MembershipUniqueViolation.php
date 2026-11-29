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

        $code = (string) $exception->getCode();
        $detail = self::detail($exception);
        $errorInfo = is_array($exception->errorInfo) ? $exception->errorInfo : [];

        if ($code === '23505') {
            return true;
        }

        if ((int) ($errorInfo[1] ?? 0) === 1062) {
            return true;
        }

        return ($code === '23000' || (string) ($errorInfo[0] ?? '') === '23000')
            && (str_contains($detail, 'unique constraint failed') || str_contains($detail, 'duplicate entry'));
    }

    public static function detail(QueryException $exception): string
    {
        $errorInfo = is_array($exception->errorInfo) ? ($exception->errorInfo[2] ?? null) : null;

        return mb_strtolower((string) ($errorInfo ?? $exception->getPrevious()?->getMessage() ?? $exception->getMessage()));
    }
}
