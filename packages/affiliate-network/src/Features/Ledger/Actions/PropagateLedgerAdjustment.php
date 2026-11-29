<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Data\FulfillmentReceipt;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Platform\LedgerSourceRef;
use Carbon\CarbonImmutable;
use RuntimeException;

final readonly class PropagateLedgerAdjustment
{
    public function __construct(private ?NetworkLedger $ledger = null) {}

    public function available(): bool
    {
        return $this->ledger !== null;
    }

    /**
     * Caller holds the root lock and runs in its owner context and
     * transaction. Never fulfill an adjustment as an independent sale.
     */
    public function execute(NetworkConversionLeg $root, NetworkConversionLeg $adjustment): void
    {
        if ($this->ledger === null || $adjustment->fulfilled_at !== null) {
            return;
        }

        if ($root->fulfilled_at === null || $root->status !== LegStatus::Posted
            || $adjustment->parent_leg_id !== (string) $root->getKey()
            || $adjustment->status !== LegStatus::Posted) {
            throw new RuntimeException('Adjustment fulfillment requires its fulfilled posted root.');
        }

        $reference = $adjustment->metadata['adjustment_reference'] ?? null;
        $reason = $adjustment->metadata['adjustment_reason'] ?? null;

        if (! is_string($reference) || $reference === '' || ! is_string($reason)) {
            throw new RuntimeException('Adjustment metadata is incomplete.');
        }

        $posted = $this->ledger->adjustPosting(
            LedgerSourceRef::forLeg($root->link_id, $root->coupon_code, (string) $root->offer_id, $root->site_id),
            (string) $root->external_reference,
            $reference,
            (int) $adjustment->revenue_minor,
            (int) $adjustment->payout_minor,
            $reason,
            (string) $root->event_type,
        );

        if ($posted === null || ! in_array($posted->status, ['pending', 'qualified', 'approved', 'paid'], true)
            || $posted->commissionMinor !== (int) $adjustment->payout_minor
            || mb_strtoupper($posted->commissionCurrency) !== mb_strtoupper((string) $adjustment->commission_currency)) {
            throw new RuntimeException('Merchant ledger failed to post the exact adjustment.');
        }

        $receipt = new FulfillmentReceipt(
            legId: (string) $adjustment->getKey(),
            adapter: 'engine-payouts',
            reference: $posted->id,
            fulfilledAt: CarbonImmutable::now(),
        );

        $metadata = $adjustment->metadata ?? [];
        $metadata['fulfilled'] = $receipt->toArray();

        $adjustment->forceFill([
            'fulfilled_at' => $receipt->fulfilledAt,
            'metadata' => $metadata,
        ])->save();
    }
}
