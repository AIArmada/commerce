<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Settings;

use Spatie\LaravelSettings\Settings;

class AffiliatePayoutSettings extends Settings
{
    public int $minimumAmount;

    /**
     * Per-currency payout minimums in minor units, e.g. ['USD' => 10000].
     *
     * @phpstan-var array<string, int>
     */
    public array $minimumAmountsByCurrency;

    public static function group(): string
    {
        return 'affiliate-payouts';
    }
}
