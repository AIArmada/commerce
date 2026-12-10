<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Exceptions;

use InvalidArgumentException;

final class AffiliateAwardPolicyLimitException extends InvalidArgumentException
{
    public static function forAmount(int $amountMinor, string $currency, ?int $policyMinMinor, ?int $policyMaxMinor): self
    {
        if ($policyMinMinor !== null && $amountMinor < $policyMinMinor) {
            return new self(sprintf(
                'Award amount [%d %s] is below the caller policy minimum of [%d %s].',
                $amountMinor,
                $currency,
                $policyMinMinor,
                $currency,
            ));
        }

        return new self(sprintf(
            'Award amount [%d %s] exceeds the caller policy maximum of [%d %s].',
            $amountMinor,
            $currency,
            (int) $policyMaxMinor,
            $currency,
        ));
    }
}
