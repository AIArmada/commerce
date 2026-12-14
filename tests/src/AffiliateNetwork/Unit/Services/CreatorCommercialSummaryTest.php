<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\CreatorCommercialSummaryQuery;

describe('CreatorCommercialSummaryQuery', function (): void {
    test('commercial outcomes sum unfulfilled legs per currency', function (): void {
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-1',
            'status' => LegStatus::Posted,
            'commission_currency' => 'MYR',
            'payout_minor' => 1000,
        ]);
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-1',
            'status' => LegStatus::Posted,
            'commission_currency' => 'MYR',
            'payout_minor' => 2000,
        ]);
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-1',
            'status' => LegStatus::Posted,
            'commission_currency' => 'USD',
            'payout_minor' => 5000,
        ]);

        $balances = app(CreatorCommercialSummaryQuery::class)->for('bal-aff-1');

        expect($balances)->toHaveKey('MYR')
            ->and($balances['MYR']->unfulfilledMinor)->toBe(3000)
            ->and($balances)->toHaveKey('USD')
            ->and($balances['USD']->unfulfilledMinor)->toBe(5000)
            ->and(app(CreatorCommercialSummaryQuery::class)->for('bal-nobody'))->toBe([]);
    });

    test('provisional and superseded legs do not contribute to outstanding outcomes', function (): void {
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-2',
            'status' => LegStatus::Pending,
            'commission_currency' => 'MYR',
            'payout_minor' => 700,
        ]);
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-2',
            'status' => LegStatus::Provisional,
            'commission_currency' => 'MYR',
            'payout_minor' => 900,
        ]);
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-2',
            'status' => LegStatus::Superseded,
            'commission_currency' => 'MYR',
            'payout_minor' => 900,
        ]);
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-2',
            'status' => LegStatus::Posted,
            'commission_currency' => 'MYR',
            'payout_minor' => 1000,
        ]);

        $balance = app(CreatorCommercialSummaryQuery::class)->for('bal-aff-2')['MYR'];

        expect($balance->pendingMinor)->toBe(700)
            ->and($balance->unfulfilledMinor)->toBe(1000)
            ->and($balance->recordedFulfillmentMinor)->toBe(0)
            ->and($balance->reversedMinor)->toBe(0);
    });
    test('recorded fulfillment is not a creator payout balance', function (): void {
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'commercial-handoff',
            'status' => LegStatus::Posted,
            'commission_currency' => 'MYR',
            'payout_minor' => 1200,
            'fulfilled_at' => now(),
        ]);

        $summary = app(CreatorCommercialSummaryQuery::class)->for('commercial-handoff')['MYR'];

        expect($summary->recordedFulfillmentMinor)->toBe(1200)
            ->and($summary->unfulfilledMinor)->toBe(0);
    });
});
