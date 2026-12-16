<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Support;

use Illuminate\Database\ConnectionInterface;

final class ConversionCustomerLock
{
    public static function acquire(
        ConnectionInterface $connection,
        ?string $ownerType,
        string | int | null $ownerId,
        string $customerType,
        string $customerId,
    ): void {
        if ($connection->transactionLevel() < 1) {
            return;
        }

        $digest = hash('sha256', implode('|', [
            'affiliate-conversion-customer',
            $ownerType ?? 'global',
            $ownerId === null ? 'global' : (string) $ownerId,
            $customerType,
            $customerId,
        ]), true);
        $parts = unpack('N2', mb_substr($digest, 0, 8));

        if (! is_array($parts) || ! isset($parts[1], $parts[2])) {
            return;
        }

        $left = $parts[1] > 0x7FFFFFFF ? $parts[1] - 0x100000000 : $parts[1];
        $right = $parts[2] > 0x7FFFFFFF ? $parts[2] - 0x100000000 : $parts[2];

        $connection->selectOne('SELECT pg_advisory_xact_lock(?, ?)', [$left, $right]);
    }
}
