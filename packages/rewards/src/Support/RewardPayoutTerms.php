<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Support;

use AIArmada\Rewards\Contracts\RewardPayoutMethodCatalog;
use InvalidArgumentException;

final class RewardPayoutTerms
{
    /**
     * Least gross backing whose installed fee leaves exactly the promised
     * net. Solved against the LIVE bound schedule by fixed-point
     * iteration from below, so the reserve is minimal and exact.
     *
     * @return array{gross_minor: int, fee_minor: int}
     */
    public static function grossForNet(
        RewardPayoutMethodCatalog $catalog,
        string $method,
        int $netMinor,
        string $currency,
    ): array {
        if ($netMinor <= 0) {
            throw new InvalidArgumentException('Payout net must be a positive minor-unit amount.');
        }

        $gross = $netMinor + $catalog->feeFor($method, $netMinor, $currency);

        for ($i = 0; $i < 100; $i++) {
            $fee = $catalog->feeFor($method, $gross, $currency);

            if ($fee < 0) {
                throw new InvalidArgumentException('Processor fee must be non-negative.');
            }

            if ($gross - $fee === $netMinor) {
                return ['gross_minor' => $gross, 'fee_minor' => $fee];
            }

            $gross = $netMinor + $fee;
        }

        throw new InvalidArgumentException('No exact program-paid gross exists for this net under the installed fee schedule.');
    }

    /**
     * Installed provider-destination details for one frozen payee ref.
     * Manual/operator rails carry no provider destination: the frozen
     * snapshot stays the operator's reconciliation authority.
     *
     * @param  array<string, mixed>  $audit  audit-only extras (payee id, display, operation key).
     * @return array<string, mixed>
     */
    public static function detailsFor(string $method, string $accountRef, array $audit = []): array
    {
        return app(RewardPayoutMethodCatalog::class)->detailsFor($method, $accountRef, $audit);
    }

    /**
     * The installed destination handle inside stored method details, or
     * null for operator rails that carry none.
     *
     * @param  array<string, mixed>  $details
     */
    public static function destinationRefFor(string $method, array $details): ?string
    {
        return app(RewardPayoutMethodCatalog::class)->destinationRefFor($method, $details);
    }

    /**
     * Validity always comes from the bound catalog's own validation
     * contract — never a local reimplementation.
     *
     * @param  array<string, mixed>  $details
     */
    public static function assertValidDestination(string $method, array $details): void
    {
        $errors = app(RewardPayoutMethodCatalog::class)->validateDestination($method, $details);

        if ($errors === []) {
            return;
        }

        $messages = [];

        foreach ($errors as $field => $message) {
            $messages[] = is_string($field) ? "{$field}: {$message}" : (string) $message;
        }

        throw new InvalidArgumentException(
            "Payout destination refused by [{$method}]: " . implode('; ', $messages)
        );
    }
}
