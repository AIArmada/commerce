<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Events;

use AIArmada\CommerceSupport\Data\RecordReference;
use Illuminate\Foundation\Events\Dispatchable;

final class SubscriptionRenewed
{
    use Dispatchable;

    public readonly RecordReference $subscription;

    public readonly ?string $purchaseId;

    public function __construct(RecordReference $subscription, ?string $purchaseId = null)
    {
        $this->subscription = $subscription;
        $this->purchaseId = $purchaseId;
    }
}
