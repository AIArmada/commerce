<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\AttributionActivity;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

test('Attribution activity updates last_seen_at', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'AFF1',
        'name' => 'Test Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $attribution = AffiliateAttribution::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => 'AFF1',
        'cart_identifier' => 'cart1',
        'last_seen_at' => Carbon::yesterday(),
        'cookie_value' => 'refresh-last-seen',
    ]);

    app(AttributionActivity::class)->touch('refresh-last-seen');

    $attribution->refresh();

    expect($attribution->last_seen_at)->toBeInstanceOf(CarbonImmutable::class);
    expect($attribution->last_seen_at->isToday())->toBeTrue();
});

test('passive landing activity preserves expiry and rejects non-landing attribution', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $affiliate = Affiliate::create([
            'code' => 'PASSIVE1',
            'name' => 'Passive Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 500,
            'currency' => 'USD',
        ]);
        $expiry = CarbonImmutable::now()->addDay()->startOfSecond();
        $attribution = AffiliateAttribution::create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'attribution_type' => 'landing',
            'cookie_value' => 'passive-last-seen',
            'last_seen_at' => CarbonImmutable::yesterday(),
            'last_cookie_seen_at' => CarbonImmutable::yesterday(),
            'expires_at' => $expiry,
        ]);
        $activity = app(AttributionActivity::class);
        DB::transaction(fn () => $activity->touchPassiveLanding($attribution->id));
        $attribution->refresh();

        expect($attribution->last_seen_at->isToday())->toBeTrue()
            ->and($attribution->last_cookie_seen_at->isToday())->toBeTrue()
            ->and($attribution->expires_at->equalTo($expiry))->toBeTrue();

        $attribution->update(['attribution_type' => 'outbound']);
        expect(fn () => DB::transaction(fn () => $activity->touchPassiveLanding($attribution->id)))
            ->toThrow(RuntimeException::class, 'Only active landing attributions');
    });
});
