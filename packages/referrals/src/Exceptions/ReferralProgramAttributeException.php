<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Exceptions;

use InvalidArgumentException;
use Throwable;

final class ReferralProgramAttributeException extends InvalidArgumentException
{
    public function __construct(
        public readonly string $attribute,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function for(string $attribute, string $message, ?Throwable $previous = null): self
    {
        return new self($attribute, $message, $previous);
    }
}
