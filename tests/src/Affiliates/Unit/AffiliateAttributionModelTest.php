<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionActivity;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionLookup;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionRemoval;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionReportingReader;
use AIArmada\Affiliates\Features\Attribution\Api\TouchpointReader;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAttributionMaintenance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateDirectory;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

describe('AffiliateAttribution Model', function (): void {
    beforeEach(function (): void {
        $this->affiliate = Affiliate::create([
            'code' => 'ATTR-TEST-' . uniqid(),
            'name' => 'Attribution Test Affiliate',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);
    });

    it('can be created with required fields', function (): void {
        $attribution = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
            'ip_address' => '192.168.1.1',
            'user_agent' => 'Mozilla/5.0',
        ]);

        expect($attribution)->toBeInstanceOf(AffiliateAttribution::class)
            ->and($attribution->getTable())->toBe('affiliate_attributions')
            ->and($attribution->affiliate_code)->toBe($this->affiliate->code)
            ->and($attribution->cart_instance)->toBe('default')
            ->and(app(AffiliateDirectory::class)->findById($attribution->affiliate_id)?->id)->toBe($this->affiliate->id)
            ->and(method_exists($attribution, 'affiliate'))->toBeFalse();
    });

    it('reads touchpoints through the attribution feature', function (): void {
        $attribution = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
        ]);

        $reader = app(TouchpointReader::class);
        expect($reader->distributionTouches((string) $attribution->getKey()))->toBe([]);

        AffiliateTouchpoint::create([
            'affiliate_attribution_id' => $attribution->id,
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'touched_at' => CarbonImmutable::now(),
        ]);

        $touches = $reader->distributionTouches((string) $attribution->getKey());
        expect($touches)->toHaveCount(1)
            ->and($touches[0]->affiliateId)->toBe($this->affiliate->id)
            ->and($touches[0]->touchedAt)->toBeInstanceOf(CarbonImmutable::class);
    });

    it('persists attribution tracking fields', function (): void {
        $attribution = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
            'source' => 'google',
            'medium' => 'cpc',
            'campaign' => 'summer_sale',
            'term' => 'affiliate marketing',
            'content' => 'banner_ad',
            'landing_url' => 'https://example.com/product',
            'referrer_url' => 'https://google.com/search',
            'cookie_value' => 'aff_cookie_123456',
            'voucher_code' => 'SUMMER20',
            'cart_identifier' => 'cart_abc123',
        ])->refresh();

        expect($attribution->source)->toBe('google')
            ->and($attribution->medium)->toBe('cpc')
            ->and($attribution->campaign)->toBe('summer_sale')
            ->and($attribution->term)->toBe('affiliate marketing')
            ->and($attribution->content)->toBe('banner_ad')
            ->and($attribution->landing_url)->toBe('https://example.com/product')
            ->and($attribution->referrer_url)->toBe('https://google.com/search')
            ->and($attribution->cookie_value)->toBe('aff_cookie_123456')
            ->and($attribution->voucher_code)->toBe('SUMMER20')
            ->and($attribution->cart_identifier)->toBe('cart_abc123');
    });

    it('keeps subject fields separate from cart fields', function (): void {
        $attribution = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'subject_key' => 'event:123',
            'subject_instance' => 'share',
        ]);

        expect($attribution->subject_key)->toBe('event:123')
            ->and($attribution->cart_identifier)->toBeNull()
            ->and($attribution->subject_instance)->toBe('share')
            ->and($attribution->cart_instance)->toBeNull();
    });

    it('prefers observed attributions over missing observation timestamps', function (): void {
        $attributes = [
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_identifier' => 'null-ordering-cart',
            'cart_instance' => 'default',
            'voucher_code' => 'NULL-ORDERING',
        ];
        $observed = AffiliateAttribution::create([
            ...$attributes,
            'last_seen_at' => CarbonImmutable::now()->subHour(),
            'source' => 'observed',
        ]);
        AffiliateAttribution::create([
            ...$attributes,
            'last_seen_at' => null,
            'source' => 'unobserved',
        ]);

        expect(app(AttributionLookup::class)->attached('null-ordering-cart', 'default')?->id)->toBe($observed->id)
            ->and(app(AttributionReportingReader::class)->latestForVoucher('null-ordering')?->source)->toBe('observed');
    });

    it('casts metadata as array', function (): void {
        $attribution = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
            'metadata' => ['custom_field' => 'value', 'tracking_id' => '12345'],
        ]);

        expect($attribution->metadata)->toBeArray()
            ->and($attribution->metadata['custom_field'])->toBe('value')
            ->and($attribution->metadata['tracking_id'])->toBe('12345');
    });

    it('casts timestamps correctly', function (): void {
        $now = Carbon::now();
        $attribution = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            'last_cookie_seen_at' => $now,
            'expires_at' => $now->copy()->addDays(30),
        ]);

        expect($attribution->first_seen_at)->toBeInstanceOf(CarbonImmutable::class)
            ->and($attribution->last_seen_at)->toBeInstanceOf(CarbonImmutable::class)
            ->and($attribution->last_cookie_seen_at)->toBeInstanceOf(CarbonImmutable::class)
            ->and($attribution->expires_at)->toBeInstanceOf(CarbonImmutable::class);
    });

    it('scopes active attributions without expiration', function (): void {
        $active = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
            'expires_at' => null,
        ]);

        $results = AffiliateAttribution::active()->get();

        expect($results->pluck('id'))->toContain($active->id);
    });

    it('scopes active attributions with future expiration', function (): void {
        $active = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
            'expires_at' => Carbon::now()->addDays(7),
        ]);

        $results = AffiliateAttribution::active()->get();

        expect($results->pluck('id'))->toContain($active->id);
    });

    it('excludes expired attributions from active scope', function (): void {
        $expired = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
            'expires_at' => Carbon::now()->subDay(),
        ]);

        $results = AffiliateAttribution::active()->get();

        expect($results->pluck('id'))->not->toContain($expired->id);
    });

    it('refreshes last seen timestamp', function (): void {
        $attribution = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
            'last_seen_at' => Carbon::now()->subHour(),
            'cookie_value' => 'refresh-model-last-seen',
        ]);

        $originalLastSeen = $attribution->last_seen_at;

        app(AttributionActivity::class)->touch('refresh-model-last-seen');
        $attribution->refresh();

        expect($attribution->last_seen_at)->toBeInstanceOf(CarbonImmutable::class)
            ->and($attribution->last_seen_at->gt($originalLastSeen))->toBeTrue()
            ->and($attribution->last_seen_at->isToday())->toBeTrue();
    });

    it('cascade deletes touchpoints on delete', function (): void {
        $attribution = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
        ]);

        AffiliateTouchpoint::create([
            'affiliate_attribution_id' => $attribution->id,
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'touchpoint_type' => 'click',
        ]);

        app(AttributionRemoval::class)->deleteMany([(string) $attribution->getKey()]);

        expect(AffiliateTouchpoint::where('affiliate_attribution_id', $attribution->id)->count())->toBe(0);
    });

    it('nulls affiliate_attribution_id on conversions when deleted', function (): void {
        $attribution = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
        ]);

        $conversion = AffiliateConversion::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'affiliate_attribution_id' => $attribution->id,
            'order_reference' => 'ORDER-001',
            'total_minor' => 10000,
            'commission_minor' => 1000,
            'commission_currency' => 'USD',
            'status' => PendingConversion::class,
        ]);

        app(AttributionRemoval::class)->deleteMany([(string) $attribution->getKey()]);
        $conversion->refresh();

        expect($conversion->affiliate_attribution_id)->toBeNull();
    });

    it('rolls back touchpoint deletion when conversion cleanup fails', function (): void {
        $attribution = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
        ]);

        $touchpoint = AffiliateTouchpoint::create([
            'affiliate_attribution_id' => $attribution->id,
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'touchpoint_type' => 'click',
        ]);

        $this->mock(ConversionAttributionMaintenance::class)
            ->shouldReceive('detachAttributions')->with([(string) $attribution->getKey()], spl_object_id($attribution->getConnection()))
            ->andThrow(new RuntimeException('cleanup failed'));

        expect(fn () => app(AttributionRemoval::class)->deleteMany([(string) $attribution->getKey()]))
            ->toThrow(RuntimeException::class, 'cleanup failed')
            ->and($attribution->fresh())->not->toBeNull()
            ->and($touchpoint->fresh())->not->toBeNull();
    });

    it('stores user id', function (): void {
        $attribution = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
            'user_id' => '11111111-1111-4111-8111-000000000011',
        ]);

        expect($attribution->user_id)->toBe('11111111-1111-4111-8111-000000000011');
    });

    it('stores owner morphs', function (): void {
        $attribution = AffiliateAttribution::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'cart_instance' => 'default',
        ]);
        $attribution->forceFill([
            'owner_type' => 'App\\Models\\User',
            'owner_id' => '11111111-1111-4111-8111-000000000011',
        ])->save();

        expect($attribution->owner_type)->toBe('App\\Models\\User')
            ->and($attribution->owner_id)->toBe('11111111-1111-4111-8111-000000000011');
    });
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
