<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Exceptions;

use InvalidArgumentException;
use Throwable;

final class RewardCouponRevocationRejected extends InvalidArgumentException
{
    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self('Coupon revocation was definitively rejected: ' . $reason, 0, $previous);
    }
}
