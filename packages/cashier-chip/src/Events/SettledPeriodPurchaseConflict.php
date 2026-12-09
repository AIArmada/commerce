<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Events;

use AIArmada\CommerceSupport\Data\RecordReference;
use Illuminate\Foundation\Events\Dispatchable;

final class SettledPeriodPurchaseConflict
{
    use Dispatchable;

    public readonly RecordReference $subscription;

    public string $purchaseId;

    public ?string $periodKey;

    public ?int $expectedAmountMinor;

    public ?int $actualAmountMinor;

    public ?string $expectedCurrency;

    public ?string $actualCurrency;

    public function __construct(
        RecordReference $subscription,
        string $purchaseId,
        ?string $periodKey = null,
        ?int $expectedAmountMinor = null,
        ?int $actualAmountMinor = null,
        ?string $expectedCurrency = null,
        ?string $actualCurrency = null,
    ) {
        $this->subscription = $subscription;
        $this->purchaseId = $purchaseId;
        $this->periodKey = $periodKey;
        $this->expectedAmountMinor = $expectedAmountMinor;
        $this->actualAmountMinor = $actualAmountMinor;
        $this->expectedCurrency = $expectedCurrency;
        $this->actualCurrency = $actualCurrency;
    }
}
