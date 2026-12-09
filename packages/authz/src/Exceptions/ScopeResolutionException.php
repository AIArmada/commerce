<?php

declare(strict_types=1);

namespace AIArmada\Authz\Exceptions;

use RuntimeException;
use Throwable;

final class ScopeResolutionException extends RuntimeException
{
    public static function forScope(mixed $scope, string $reason, ?Throwable $previous = null): self
    {
        return new self(
            sprintf(
                'Unable to resolve the requested authorization scope (%s): %s',
                get_debug_type($scope),
                $reason,
            ),
            previous: $previous,
        );
    }
}
