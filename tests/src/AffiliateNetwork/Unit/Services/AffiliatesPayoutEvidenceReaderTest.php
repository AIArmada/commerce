<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliatesPayoutEvidenceReader;

function allocationRow(array $overrides = []): array
{
    return array_merge([
        'conversion_id' => 'conv-1',
        'source_reference' => 'EXT-1',
        'source_ref' => 'offer-1',
        'accepted_external_leg_id' => 'leg-1',
        'affiliate_id' => 'aff-1',
        'program_id' => 'program-1',
        'currency' => 'MYR',
        'commission_minor' => 1000,
        'verified_paid_minor' => 1000,
        'allocation_linked' => true,
        'allocation_valid' => true,
        'state' => 'verified_paid',
        'payout_id' => 'payout-1',
        'payout_status' => 'completed',
        'verified_paid_at' => '2026-12-16T00:00:00+00:00',
        'settlement_confirmation_key' => 'confirm-1',
    ], $overrides);
}

it('requires leg, source and program identity for AffiliateLedger payout evidence', function (): void {
    $source = new class
    {
        /** @var list<array<string, mixed>> */
        public array $rows = [];

        public function forSourceReference(string $reference): array
        {
            return $this->rows;
        }
    };
    $reader = new AffiliatesPayoutEvidenceReader($source);

    $source->rows = [allocationRow()];
    expect($reader->payoutsForObligation('aff-1', 'leg-1', 'EXT-1', 'MYR', 'offer-1', 'program-1'))?->toHaveCount(1);

    $source->rows = [allocationRow(['accepted_external_leg_id' => 'other-leg'])];
    expect($reader->payoutsForObligation('aff-1', 'leg-1', 'EXT-1', 'MYR', 'offer-1', 'program-1'))->toBe([]);

    $source->rows = [allocationRow(['source_ref' => 'coupon:other:CODE'])];
    expect($reader->payoutsForObligation('aff-1', 'leg-1', 'EXT-1', 'MYR', 'offer-1', 'program-1'))->toBe([]);

    $source->rows = [allocationRow(['program_id' => 'program-2'])];
    expect($reader->payoutsForObligation('aff-1', 'leg-1', 'EXT-1', 'MYR', 'offer-1', 'program-1'))->toBe([]);

    $row = allocationRow();
    unset($row['accepted_external_leg_id'], $row['source_ref']);
    $source->rows = [$row];
    expect($reader->payoutsForObligation('aff-1', 'leg-1', 'EXT-1', 'MYR', 'offer-1', 'program-1'))->toBeNull();

    $source->rows = [allocationRow(), allocationRow(['conversion_id' => 'conv-2', 'payout_id' => 'payout-2', 'settlement_confirmation_key' => 'confirm-2'])];
    expect($reader->payoutsForObligation('aff-1', 'leg-1', 'EXT-1', 'MYR', 'offer-1', 'program-1'))->toBeNull();

    $source->rows = [allocationRow(['state' => 'allocated', 'verified_paid_minor' => 0, 'verified_paid_at' => null, 'settlement_confirmation_key' => null, 'payout_status' => 'approved'])];
    expect($reader->payoutsForObligation('aff-1', 'leg-1', 'EXT-1', 'MYR', 'offer-1', 'program-1'))->toBe([]);

    $unpaid = allocationRow(['conversion_id' => 'conv-unpaid', 'verified_paid_minor' => 0, 'allocation_linked' => false, 'allocation_valid' => false, 'payout_status' => null]);
    $source->rows = [allocationRow(), $unpaid];
    expect($reader->payoutsForObligation('aff-1', 'leg-1', 'EXT-1', 'MYR', 'offer-1', 'program-1'))->toBeNull();

    $source->rows = [$unpaid, allocationRow()];
    expect($reader->payoutsForObligation('aff-1', 'leg-1', 'EXT-1', 'MYR', 'offer-1', 'program-1'))->toBeNull();

    $source->rows = [allocationRow(['verified_paid_minor' => 0, 'allocation_linked' => true, 'allocation_valid' => false])];
    expect($reader->payoutsForObligation('aff-1', 'leg-1', 'EXT-1', 'MYR', 'offer-1', 'program-1'))->toBeNull();
});

it('rejects ambiguous adjustment conversion identities regardless of payout or amount', function (): void {
    $source = new class
    {
        /** @var list<array<string, mixed>> */
        public array $rows = [];

        public function forSourceReference(string $reference): array
        {
            return $this->rows;
        }
    };
    $reader = new AffiliatesPayoutEvidenceReader($source);
    $adjustment = allocationRow(['conversion_id' => 'adjustment-1', 'conversion_type' => 'adjustment', 'commission_minor' => -200, 'verified_paid_minor' => -200]);
    $otherPayout = array_merge($adjustment, ['payout_id' => 'payout-2', 'settlement_confirmation_key' => 'confirm-2']);
    $unpaid = array_merge($adjustment, ['verified_paid_minor' => 0, 'allocation_linked' => false, 'allocation_valid' => false, 'payout_status' => null]);

    $source->rows = [allocationRow(), $adjustment];
    expect($reader->payoutsForObligation('aff-1', 'leg-1', 'EXT-1', 'MYR', 'offer-1', 'program-1'))?->toHaveCount(2);

    foreach ([[$adjustment, $otherPayout], [$unpaid, $adjustment], [$adjustment, $unpaid]] as $duplicates) {
        $source->rows = [allocationRow(), ...$duplicates];
        expect($reader->payoutsForObligation('aff-1', 'leg-1', 'EXT-1', 'MYR', 'offer-1', 'program-1'))->toBeNull();
    }
});
