<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Events;

use AIArmada\CommerceSupport\Data\RecordReference;
use Illuminate\Foundation\Events\Dispatchable;

final class SubscriptionRenewalFailed
{
    use Dispatchable;

    public readonly RecordReference $subscription;

    public string $reason;

    public function __construct(RecordReference $subscription, string $reason = '')
    {
        $this->subscription = $subscription;
        $this->reason = $reason;
    }
}
