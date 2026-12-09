<?php

declare(strict_types=1);

namespace AIArmada\Authz\Exceptions;

use RuntimeException;
use Throwable;

final class ScopeRestorationException extends RuntimeException
{
    public static function forScope(mixed $scope, Throwable $failure, ?Throwable $previous = null): self
    {
        return new self(
            sprintf(
                'Unable to restore the previous authorization scope (%s): %s',
                get_debug_type($scope),
                $failure->getMessage(),
            ),
            previous: $previous,
        );
    }
}
