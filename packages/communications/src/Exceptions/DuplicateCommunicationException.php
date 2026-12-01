<?php

declare(strict_types=1);

namespace AIArmada\Communications\Exceptions;

use RuntimeException;

final class DuplicateCommunicationException extends RuntimeException
{
    public function __construct(string $idempotencyKey)
    {
        parent::__construct('Duplicate communication detected for idempotency key: ' . $idempotencyKey);
    }
}
