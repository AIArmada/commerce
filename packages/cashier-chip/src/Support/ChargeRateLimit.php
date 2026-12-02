<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Support;

use AIArmada\CashierChip\Exceptions\IncompletePayment;
use AIArmada\CashierChip\Payment\Payment;
use AIArmada\Chip\Data\PurchaseData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;

final class ChargeRateLimit
{
    public static function consume(Model $billable, ?string $clientId): void
    {
        $key = self::key($billable, $clientId);
        $limit = (int) config('cashier-chip.rate_limits.charges_per_minute', 30);

        if ($limit > 0 && RateLimiter::hit($key, 60) <= $limit) {
            return;
        }

        throw new IncompletePayment(
            new Payment(PurchaseData::from([
                'id' => 'rate_limited',
                'status' => 'error',
                'purchase' => ['currency' => config('cashier-chip.currency', 'MYR'), 'total' => 0],
            ])),
            'Rate limit exceeded. Please wait before making another charge.'
        );
    }

    private static function key(Model $billable, ?string $clientId): string
    {
        $identity = $clientId !== null && $clientId !== ''
            ? ['chip', $clientId]
            : ['billable', $billable->getConnectionName() ?? config('database.default'), $billable->getMorphClass(), (string) $billable->getKey()];

        return 'cashier-chip:charge:' . hash('sha256', serialize($identity));
    }
}
