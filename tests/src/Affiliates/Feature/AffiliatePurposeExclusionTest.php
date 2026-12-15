<?php

declare(strict_types=1);

use AIArmada\Affiliates\Data\AffiliateConversionData;
use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Conversions\Actions\AllocateUplineCommissions;
use AIArmada\Affiliates\Features\Conversions\Actions\ApplyConversionAccounting;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionMaturity;
use AIArmada\Affiliates\Features\Conversions\Api\PerformanceBonusPosting;
use AIArmada\Affiliates\Features\Conversions\Api\PerformanceBonusQueries;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\QualifiedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Actions\ClaimScheduledPayout;
use AIArmada\Affiliates\Features\Payouts\Actions\CreatePayout;
use AIArmada\Affiliates\Features\Upline\Api\RankQualificationApi;
use AIArmada\Affiliates\Features\Upline\Api\UplineApi;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateRank;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateUpline;
use AIArmada\Affiliates\Features\Webhooks\Api\WebhookApi;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Str;

test('commercial purpose scope includes unmarked and general profiles only', function (): void {
    $plain = createTestAffiliate(['code' => 'PURP-PLAIN']);
    $general = createTestAffiliate(['code' => 'PURP-GENERAL', 'purpose' => Affiliate::PURPOSE_GENERAL]);
    $mixedCaseGeneral = createTestAffiliate(['code' => 'PURP-GENERAL-MIXED', 'purpose' => 'GeNeRaL ']);
    $tagged = createTestAffiliate(['code' => 'PURP-TAGGED', 'purpose' => 'host_attribution_only']);

    $ids = Affiliate::query()->whereCommercialPurpose()->pluck('id')->map(fn ($id): string => (string) $id)->all();

    expect($ids)->toContain((string) $plain->getKey())
        ->and($ids)->toContain((string) $general->getKey())
        ->and($ids)->toContain((string) $mixedCaseGeneral->getKey())
        ->and($ids)->not->toContain((string) $tagged->getKey());

    expect($plain->isCommercialPurpose())->toBeTrue()
        ->and($general->isCommercialPurpose())->toBeTrue()
        ->and($mixedCaseGeneral->isCommercialPurpose())->toBeTrue()
        ->and($tagged->isCommercialPurpose())->toBeFalse();
});

test('direct rank operations cannot assign ranks to purpose-tagged affiliates', function (): void {
    $tagged = createTestAffiliate(['code' => 'PURP-RANK', 'purpose' => 'host_attribution_only']);
    $rank = AffiliateRank::create([
        'name' => 'Purpose Rank',
        'slug' => 'purpose-rank',
        'level' => 1,
        'min_personal_sales' => 0,
        'min_team_sales' => 0,
        'commission_rate_basis_points' => 0,
        'min_active_downlines' => 0,
        'currency' => 'USD',
    ]);
    $service = app(RankQualificationApi::class);

    expect($service->evaluate((string) $tagged->getKey()))->toBeNull();
    $service->processRankChange((string) $tagged->getKey());

    expect(fn () => $service->assignRank((string) $tagged->getKey(), (string) $rank->getKey()))
        ->toThrow(InvalidArgumentException::class);
    expect($tagged->fresh()->rank_id)->toBeNull();

    $alreadyRanked = createTestAffiliate(['code' => 'PURP-RANK-KEEP']);
    $service->assignRank((string) $alreadyRanked->getKey(), (string) $rank->getKey());
    $alreadyRanked->forceFill(['purpose' => 'host_attribution_only'])->save();
    $service->processRankChange((string) $alreadyRanked->refresh()->getKey());

    expect($alreadyRanked->fresh()->rank_id)->toBe($rank->getKey());
});

test('upline operations exclude tagged affiliates and reject direct enrollment', function (): void {
    config(['affiliates.upline.enabled' => true]);

    $service = app(UplineApi::class);
    $root = createTestAffiliate(['code' => 'PURP-UPROOT']);
    $commercial = createTestAffiliate(['code' => 'PURP-UPCHILD']);
    $tagged = createTestAffiliate(['code' => 'PURP-UPTAGGED', 'purpose' => 'host_attribution_only']);

    $service->add((string) $root->getKey());
    $service->add((string) $commercial->getKey(), (string) $root->getKey());

    expect(fn () => $service->add((string) $tagged->getKey(), (string) $root->getKey()))
        ->toThrow(InvalidArgumentException::class);

    AffiliateUpline::query()->create([
        'ancestor_id' => $root->getKey(),
        'descendant_id' => $tagged->getKey(),
        'depth' => 1,
    ]);

    expect($service->activeDownlineCount((string) $root->getKey()))->toBe(1)
        ->and(app(UplineApi::class)->descendantCount((string) $root->getKey()))->toBe(1)
        ->and($service->teamSales((string) $tagged->getKey()))->toBe(0);
});

test('scheduled payout claims refuse purpose-tagged affiliates', function (): void {
    $tagged = createTestAffiliate(['code' => 'PURP-CLAIM', 'purpose' => 'host_reward_recipient']);

    AffiliateBalance::query()->create([
        'affiliate_id' => $tagged->getKey(),
        'currency' => 'USD',
        'holding_minor' => 0,
        'available_minor' => 50000,
        'lifetime_earnings_minor' => 50000,
        'minimum_payout_minor' => 0,
    ]);

    $claim = app(ClaimScheduledPayout::class);

    expect($claim->isEligibleSnapshot((string) $tagged->getKey(), 0, 'test-payer', 'USD'))->toBeFalse()
        ->and($claim->handle((string) $tagged->getKey(), 0, 'test-payer', 'USD'))->toBeNull();
});

test('manual payout creation refuses approved conversions for purpose-tagged affiliates', function (): void {
    $tagged = createTestAffiliate(['code' => 'PURP-PAYOUT', 'purpose' => 'share_member']);
    $conversion = AffiliateConversion::create([
        'affiliate_id' => $tagged->getKey(),
        'affiliate_code' => $tagged->code,
        'external_reference' => 'PURP-PAYOUT-' . Str::uuid(),
        'subject_key' => 'ticket:' . Str::uuid(),
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::now(),
        'subtotal_minor' => 10000,
        'total_minor' => 10000,
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'currency' => 'USD',
        'commission_currency' => 'USD',
    ]);

    expect(fn () => app(CreatePayout::class)->handle([(string) $conversion->getKey()]))
        ->toThrow(InvalidArgumentException::class, 'Only commercial-purpose');
});

test('reward-award backings remain payable through the separate award settlement flow', function (): void {
    config(['affiliates.payouts.reward_award_settlement.enabled' => true]);

    $recipient = createTestAffiliate(['code' => 'PURP-HOST-REWARD-PAYOUT', 'purpose' => 'host_reward_recipient']);
    $conversion = AffiliateConversion::create([
        'affiliate_id' => $recipient->getKey(),
        'affiliate_code' => $recipient->code,
        'external_reference' => 'PURP-HOST-REWARD-PAYOUT-' . Str::uuid(),
        'conversion_type' => 'reward_award',
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::now(),
        'subtotal_minor' => 0,
        'value_minor' => 0,
        'commission_minor' => 1000,
        'commission_currency' => 'USD',
    ]);

    AffiliateBalance::query()->create([
        'affiliate_id' => $recipient->getKey(),
        'currency' => 'USD',
        'holding_minor' => 0,
        'available_minor' => 1000,
        'lifetime_earnings_minor' => 1000,
        'minimum_payout_minor' => 0,
    ]);

    $payout = app(CreatePayout::class)->handle([(string) $conversion->getKey()]);

    expect($payout->conversion_count)->toBe(1)
        ->and($payout->total_minor)->toBe(1000);
});

test('reward-award settlement is blocked when the explicit switch is off', function (): void {
    config(['affiliates.payouts.reward_award_settlement.enabled' => false]);

    $recipient = createTestAffiliate(['code' => 'PURP-HOST-REWARD-PAYOUT-OFF', 'purpose' => 'host_reward_recipient']);
    $conversion = AffiliateConversion::create([
        'affiliate_id' => $recipient->getKey(),
        'affiliate_code' => $recipient->code,
        'external_reference' => 'PURP-HOST-REWARD-PAYOUT-OFF-' . Str::uuid(),
        'conversion_type' => 'reward_award',
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::now(),
        'subtotal_minor' => 0,
        'value_minor' => 0,
        'commission_minor' => 1000,
        'commission_currency' => 'USD',
    ]);

    expect(fn () => app(CreatePayout::class)->handle([(string) $conversion->getKey()]))
        ->toThrow(InvalidArgumentException::class, 'Only commercial-purpose');
});

test('reward-award settlement switch never permits mixed purchase payouts', function (): void {
    config(['affiliates.payouts.reward_award_settlement.enabled' => true]);

    $recipient = createTestAffiliate(['code' => 'PURP-HOST-REWARD-MIXED', 'purpose' => 'host_reward_recipient']);
    $conversions = collect(['reward_award', 'purchase'])->map(fn (string $type): AffiliateConversion => AffiliateConversion::create([
        'affiliate_id' => $recipient->getKey(),
        'affiliate_code' => $recipient->code,
        'external_reference' => 'PURP-HOST-REWARD-MIXED-' . $type . '-' . Str::uuid(),
        'conversion_type' => $type,
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::now(),
        'subtotal_minor' => 1000,
        'total_minor' => 1000,
        'value_minor' => 1000,
        'commission_minor' => 100,
        'commission_currency' => 'USD',
    ]));

    expect(fn () => app(CreatePayout::class)->handle($conversions->map(fn (AffiliateConversion $conversion): string => (string) $conversion->getKey())->all()))
        ->toThrow(InvalidArgumentException::class, 'Only commercial-purpose');
});

test('performance bonus awards skip purpose-tagged affiliates', function (): void {
    $commercial = createTestAffiliate(['code' => 'PURP-BONUS-OK']);
    $tagged = createTestAffiliate(['code' => 'PURP-BONUS-SKIP', 'purpose' => 'host_attribution_only']);

    $bonuses = [
        [
            'affiliate_id' => (string) $commercial->getKey(),
            'bonus_type' => 'top_performer',
            'amount_minor' => 1000,
            'currency' => 'USD',
            'reason' => 'purpose exclusion test',
            'metrics' => ['period' => '2026-10', 'position' => 1, 'observed_from' => CarbonImmutable::parse('2026-10-01')->startOfMonth()->format('Y-m-d\TH:i:s.uP'), 'observed_until' => CarbonImmutable::parse('2026-10-01')->endOfMonth()->format('Y-m-d\TH:i:s.uP')],
        ],
        [
            'affiliate_id' => (string) $tagged->getKey(),
            'bonus_type' => 'top_performer',
            'amount_minor' => 1000,
            'currency' => 'USD',
            'reason' => 'purpose exclusion test',
            'metrics' => ['period' => '2026-10', 'position' => 2, 'observed_from' => CarbonImmutable::parse('2026-10-01')->startOfMonth()->format('Y-m-d\TH:i:s.uP'), 'observed_until' => CarbonImmutable::parse('2026-10-01')->endOfMonth()->format('Y-m-d\TH:i:s.uP')],
        ],
    ];

    expect(fn (): int => app(PerformanceBonusPosting::class)->award($bonuses))->toThrow(FinancialValuationUnavailable::class)
        ->and(AffiliateConversion::query()->where('affiliate_id', $commercial->getKey())->whereNotNull('performance_bonus_key')->exists())->toBeFalse()
        ->and(AffiliateConversion::query()->where('affiliate_id', $tagged->getKey())->whereNotNull('performance_bonus_key')->exists())->toBeFalse();
});

test('conversion maturity skips purpose-tagged affiliates', function (): void {
    config(['affiliates.payouts.maturity_days' => 30]);

    $tagged = createTestAffiliate(['code' => 'PURP-MATURE', 'purpose' => 'host_attribution_only']);

    $conversion = AffiliateConversion::create([
        'affiliate_id' => $tagged->getKey(),
        'affiliate_code' => $tagged->code,
        'external_reference' => 'PURP-MAT-' . uniqid(),
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'commission_currency' => 'USD',
        'status' => QualifiedConversion::class,
        'occurred_at' => CarbonImmutable::now()->subDays(60),
    ]);

    $matured = app(ConversionMaturity::class)->process();

    expect($matured)->toBe(0)
        ->and($conversion->fresh()->status->getValue())->toBe(QualifiedConversion::value());
});

test('upline allocation skips purpose-tagged earners and ancestors', function (): void {
    config([
        'affiliates.payouts.multi_level.enabled' => true,
        'affiliates.payouts.multi_level.levels' => [0.1],
        'affiliates.events.dispatch_conversion' => false,
        'affiliates.events.dispatch_webhooks' => false,
    ]);

    $taggedEarner = createTestAffiliate(['code' => 'PURP-UPLINE-EARNER', 'purpose' => 'host_attribution_only']);
    $commercialParent = createTestAffiliate(['code' => 'PURP-UPLINE-PARENT']);
    $taggedEarner->forceFill(['parent_affiliate_id' => $commercialParent->getKey()])->save();

    $action = new AllocateUplineCommissions(
        app(Dispatcher::class),
        app(WebhookApi::class),
        app(ApplyConversionAccounting::class),
    );

    $status = ConversionStatus::fromString(PendingConversion::class);

    $action->handle([new AffiliateConversionData(
        id: (string) Str::uuid(),
        affiliateId: (string) $taggedEarner->getKey(),
        affiliateCode: $taggedEarner->code,
        uplineLevels: [['level' => 1, 'share' => 0.05]],
        commissionMinor: 1000,
        commissionCurrency: 'USD',
    )], false, $status, null);

    expect(AffiliateConversion::query()->where('channel', 'upline')->exists())->toBeFalse();

    $grandparent = createTestAffiliate(['code' => 'PURP-UPLINE-GP']);
    $taggedParent = createTestAffiliate(['code' => 'PURP-UPLINE-TP', 'purpose' => 'host_attribution_only', 'parent_affiliate_id' => $grandparent->getKey()]);
    $child = createTestAffiliate(['code' => 'PURP-UPLINE-CHILD', 'parent_affiliate_id' => $taggedParent->getKey()]);

    config(['affiliates.payouts.multi_level.levels' => [0.1, 0.05]]);

    $posting = AffiliateConversion::create([
        'affiliate_id' => $child->getKey(),
        'affiliate_code' => $child->code,
        'commission_minor' => 1000,
        'commission_currency' => 'USD',
        'status' => PendingConversion::class,
        'occurred_at' => now(),
    ]);
    $action->handle([new AffiliateConversionData(
        id: (string) $posting->getKey(),
        affiliateId: (string) $child->getKey(),
        affiliateCode: $child->code,
        uplineLevels: [['level' => 1, 'share' => 0.05], ['level' => 2, 'share' => 0.05]],
        commissionMinor: 1000,
        commissionCurrency: 'USD',
    )], false, $status, null);

    expect(AffiliateConversion::query()->where('affiliate_id', $taggedParent->getKey())->where('channel', 'upline')->exists())->toBeFalse()
        ->and(AffiliateConversion::query()->where('affiliate_id', $grandparent->getKey())->where('channel', 'upline')->exists())->toBeTrue();
});

test('leaderboard excludes purpose-tagged affiliates', function (): void {
    $tagged = createTestAffiliate(['code' => 'PURP-LEAD', 'purpose' => 'host_attribution_only']);

    AffiliateConversion::create([
        'affiliate_id' => $tagged->getKey(),
        'affiliate_code' => $tagged->code,
        'external_reference' => 'PURP-LEAD-' . uniqid(),
        'value_minor' => 99999999,
        'commission_minor' => 1000,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::now(),
    ]);

    $rows = app(PerformanceBonusQueries::class)->getLeaderboard(
        CarbonImmutable::now()->startOfMonth(),
        CarbonImmutable::now()->endOfMonth(),
    );

    $ids = array_column($rows, 'affiliate_id');

    expect($ids)->not->toContain((string) $tagged->getKey());
});
