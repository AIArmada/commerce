<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support;

use AIArmada\Affiliates\Contracts\CommissionPayerResolver;
use AIArmada\Affiliates\Data\CommissionPayerContext;
use InvalidArgumentException;
use LogicException;

final class PayerReference
{
    public static function validate(mixed $reference): string
    {
        if (! is_string($reference) || $reference === '' || mb_trim($reference) !== $reference || mb_strlen($reference) > 120) {
            throw new InvalidArgumentException('An explicit valid legal payer reference is required.');
        }

        return $reference;
    }

    public static function configured(): ?string
    {
        $reference = config('affiliates.accounting.single_payer_reference');

        return $reference === null ? null : self::validate($reference);
    }

    public static function resolve(CommissionPayerContext $context): string
    {
        $configured = self::configured();

        if (app()->bound(CommissionPayerResolver::class)) {
            $resolved = self::validate(app(CommissionPayerResolver::class)->resolve($context));

            if ($configured !== null && $configured !== $resolved) {
                throw new LogicException('Resolved payer conflicts with the configured single-payer authority.');
            }

            return $resolved;
        }

        return $configured ?? throw new LogicException('Commission posting requires an explicit host-approved payer authority.');
    }

    public static function forRecord(mixed $reference): string
    {
        $configured = self::configured();
        $resolved = self::validate($reference ?? $configured);

        if ($configured !== null && $configured !== $resolved) {
            throw new LogicException('Record payer conflicts with the configured single-payer authority.');
        }

        return $resolved;
    }
}
