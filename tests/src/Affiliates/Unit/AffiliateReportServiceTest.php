<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Actions\RecordAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Reporting\Api\ReportingApi;
use AIArmada\Affiliates\States\Active;
use AIArmada\Affiliates\Support\IpHasher;
use AIArmada\CommerceSupport\Settings\ExchangeRateSettings;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    Artisan::call('settings:clear-cache');

    $this->affiliate = Affiliate::create([
        'code' => 'REPORT-1',
        'name' => 'Reporter',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 100,
        'currency' => 'USD',
    ]);

    $this->cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $this->affiliate->getKey(), $this->cart);
});

test('affiliate report service summarizes totals and utm', function (): void {
    $recordAffiliateConversion = app(RecordAffiliateConversion::class);

    $cart = $this->cart;
    app(CartAttribution::class)->attach((string) $this->affiliate->getKey(), $cart, [
        'source' => 'newsletter',
        'campaign' => 'spring',
    ]);

    $recordAffiliateConversion->record($cart, [
        'order_reference' => 'RPT-1',
        'subtotal' => 1000,
    ]);

    $recordAffiliateConversion->record($cart, [
        'order_reference' => 'RPT-2',
        'subtotal' => 2000,
    ]);

    $summary = app(ReportingApi::class)->affiliateSummary($this->affiliate->getKey());

    expect($summary['totals']['commission_minor'])->toBe(30)
        ->and($summary['totals']['conversions'])->toBe(2)
        ->and($summary['utm']['campaigns']['spring'])->toBe(2);
});

test('affiliate report service prefers neutral revenue fields and attribution first seen dates', function (): void {
    $occurredAt = now()->subDay()->startOfHour();

    AffiliateAttribution::create([
        'affiliate_id' => $this->affiliate->getKey(),
        'affiliate_code' => $this->affiliate->code,
        'subject_key' => 'event:ramadan-1',
        'subject_instance' => 'share',
        'first_seen_at' => $occurredAt,
    ]);

    AffiliateConversion::create([
        'affiliate_id' => $this->affiliate->getKey(),
        'affiliate_code' => $this->affiliate->code,
        'subject_key' => 'event:ramadan-1',
        'subject_instance' => 'share',
        'external_reference' => 'REG-1001',
        'conversion_type' => 'registration',
        'subtotal_minor' => 0,
        'value_minor' => 4200,
        'total_minor' => 9900,
        'commission_minor' => 420,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => $occurredAt,
        'source' => 'whatsapp',
        'campaign' => 'ramadan',
    ]);

    $service = app(ReportingApi::class);
    $startDate = $occurredAt->copy()->subHour();
    $endDate = $occurredAt->copy()->addHour();

    $summary = $service->getSummary($startDate, $endDate);
    $topAffiliates = $service->getTopAffiliates($startDate, $endDate);
    $trend = $service->getConversionTrend($startDate, $endDate);
    $affiliateSummary = $service->affiliateSummary($this->affiliate->getKey());

    expect($summary)->toMatchArray([
        'attributions' => 1,
        'conversions' => 1,
        'revenue_minor' => 4200,
        'commission_minor' => 420,
    ]);

    expect($topAffiliates[0])->toMatchArray([
        'affiliate_id' => $this->affiliate->getKey(),
        'affiliate_code' => $this->affiliate->code,
        'revenue_minor' => 4200,
        'commission_minor' => 420,
    ]);

    expect($trend[0])->toMatchArray([
        'conversions' => 1,
        'revenue_minor' => 4200,
        'commission_minor' => 420,
    ]);

    expect($affiliateSummary['totals'])->toMatchArray([
        'commission_minor' => 420,
        'revenue_minor' => 4200,
        'conversions' => 1,
        'ltv_minor' => 4200,
    ]);
});

test('affiliate report service returns top subjects with visits and conversions', function (): void {
    $occurredAt = now()->subHours(2)->startOfMinute();

    $eventAttribution = AffiliateAttribution::create([
        'affiliate_id' => $this->affiliate->getKey(),
        'affiliate_code' => $this->affiliate->code,
        'subject_type' => 'event',
        'subject_key' => 'event:ramadan-1',
        'subject_instance' => 'share',
        'subject_title_snapshot' => 'Ramadan Night',
        'first_seen_at' => $occurredAt,
    ]);

    AffiliateTouchpoint::create([
        'affiliate_attribution_id' => $eventAttribution->getKey(),
        'affiliate_id' => $this->affiliate->getKey(),
        'affiliate_code' => $this->affiliate->code,
        'subject_type' => 'event',
        'subject_key' => 'event:ramadan-1',
        'subject_instance' => 'share',
        'subject_title_snapshot' => 'Ramadan Night',
        'touched_at' => $occurredAt,
    ]);

    AffiliateTouchpoint::create([
        'affiliate_attribution_id' => $eventAttribution->getKey(),
        'affiliate_id' => $this->affiliate->getKey(),
        'affiliate_code' => $this->affiliate->code,
        'subject_type' => 'event',
        'subject_key' => 'event:ramadan-1',
        'subject_instance' => 'share',
        'subject_title_snapshot' => 'Ramadan Night',
        'touched_at' => $occurredAt->copy()->addMinute(),
    ]);

    AffiliateConversion::create([
        'affiliate_id' => $this->affiliate->getKey(),
        'affiliate_code' => $this->affiliate->code,
        'affiliate_attribution_id' => $eventAttribution->getKey(),
        'subject_type' => 'event',
        'subject_key' => 'event:ramadan-1',
        'subject_instance' => 'share',
        'subject_title_snapshot' => 'Ramadan Night',
        'external_reference' => 'REG-2001',
        'conversion_type' => 'registration',
        'subtotal_minor' => 0,
        'value_minor' => 4200,
        'total_minor' => 4200,
        'commission_minor' => 420,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => $occurredAt,
    ]);

    $speakerAttribution = AffiliateAttribution::create([
        'affiliate_id' => $this->affiliate->getKey(),
        'affiliate_code' => $this->affiliate->code,
        'subject_type' => 'speaker',
        'subject_key' => 'speaker:ustaz-1',
        'subject_instance' => 'share',
        'subject_title_snapshot' => 'Ustaz Example',
        'first_seen_at' => $occurredAt,
    ]);

    AffiliateTouchpoint::create([
        'affiliate_attribution_id' => $speakerAttribution->getKey(),
        'affiliate_id' => $this->affiliate->getKey(),
        'affiliate_code' => $this->affiliate->code,
        'subject_type' => 'speaker',
        'subject_key' => 'speaker:ustaz-1',
        'subject_instance' => 'share',
        'subject_title_snapshot' => 'Ustaz Example',
        'touched_at' => $occurredAt,
    ]);

    $subjects = app(ReportingApi::class)->getTopSubjects(
        $occurredAt->copy()->subHour(),
        $occurredAt->copy()->addHour(),
    );

    expect($subjects[0])->toMatchArray([
        'subject_type' => 'event',
        'subject_key' => 'event:ramadan-1',
        'subject_title_snapshot' => 'Ramadan Night',
        'visits' => 2,
        'attributions' => 1,
        'conversions' => 1,
        'revenue_minor' => 4200,
        'commission_minor' => 420,
    ]);

    expect($subjects[1])->toMatchArray([
        'subject_type' => 'speaker',
        'subject_key' => 'speaker:ustaz-1',
        'subject_title_snapshot' => 'Ustaz Example',
        'visits' => 1,
        'attributions' => 1,
        'conversions' => 0,
        'revenue_minor' => 0,
        'commission_minor' => 0,
    ]);
});

test('affiliate report service refuses to blend mixed-currency totals without rates', function (): void {
    $occurredAt = now()->subDay()->startOfHour();

    foreach ([
        ['currency' => 'USD', 'value' => 10000, 'commission' => 1000, 'ref' => 'MC-USD-1'],
        ['currency' => 'MYR', 'value' => 47000, 'commission' => 4700, 'ref' => 'MC-MYR-1'],
    ] as $leg) {
        AffiliateConversion::create([
            'affiliate_id' => $this->affiliate->getKey(),
            'affiliate_code' => $this->affiliate->code,
            'subject_key' => 'order:' . $leg['ref'],
            'subject_instance' => 'share',
            'external_reference' => $leg['ref'],
            'conversion_type' => 'purchase',
            'subtotal_minor' => $leg['value'],
            'value_minor' => $leg['value'],
            'commission_minor' => $leg['commission'],
            'commission_currency' => $leg['currency'],
            'status' => ApprovedConversion::class,
            'occurred_at' => $occurredAt,
        ]);
    }

    config(['affiliates.currency.default' => 'USD']);

    $service = app(ReportingApi::class);
    $summary = $service->getSummary($occurredAt->copy()->subHour(), $occurredAt->copy()->addHour());

    expect($summary['conversions'])->toBe(2)
        ->and($summary['revenue_minor'])->toBeNull()
        ->and($summary['commission_minor'])->toBeNull()
        ->and($summary['converted'])->toBeFalse()
        ->and($summary['valuation_failures'])->toBe(['revenue' => 'rate_unavailable', 'commission' => 'rate_unavailable'])
        ->and($summary['by_currency']['USD'])->toMatchArray(['conversions' => 1, 'revenue_minor' => 10000, 'commission_minor' => 1000])
        ->and($summary['by_currency']['MYR'])->toMatchArray(['conversions' => 1, 'revenue_minor' => 47000, 'commission_minor' => 4700]);
});

test('affiliate report service converts mixed-currency totals when rates exist', function (): void {
    $occurredAt = now()->subDay()->startOfHour();

    foreach ([
        ['currency' => 'USD', 'value' => 10000, 'commission' => 1000, 'ref' => 'MC-USD-2'],
        ['currency' => 'MYR', 'value' => 47000, 'commission' => 9400, 'ref' => 'MC-MYR-2'],
    ] as $leg) {
        AffiliateConversion::create([
            'affiliate_id' => $this->affiliate->getKey(),
            'affiliate_code' => $this->affiliate->code,
            'subject_key' => 'order:' . $leg['ref'],
            'subject_instance' => 'share',
            'external_reference' => $leg['ref'],
            'conversion_type' => 'purchase',
            'subtotal_minor' => $leg['value'],
            'value_minor' => $leg['value'],
            'commission_minor' => $leg['commission'],
            'commission_currency' => $leg['currency'],
            'status' => ApprovedConversion::class,
            'occurred_at' => $occurredAt,
        ]);
    }

    config(['affiliates.currency.default' => 'USD']);
    (new ExchangeRateSettings(['base' => 'USD', 'rates' => ['MYR' => 4.7], 'history' => [$occurredAt->copy()->subDay()->format('Y-m-d') => ['MYR' => 4.7]]]))->save();

    $service = app(ReportingApi::class);
    $startDate = $occurredAt->copy()->subHour();
    $endDate = $occurredAt->copy()->addHour();

    $summary = $service->getSummary($startDate, $endDate);

    expect($summary['revenue_minor'])->toBe(20000)
        ->and($summary['commission_minor'])->toBe(3000)
        ->and($summary['currency'])->toBe('USD')
        ->and($summary['converted'])->toBeTrue();

    $topAffiliates = $service->getTopAffiliates($startDate, $endDate);
    $byCurrency = collect($topAffiliates)->mapWithKeys(fn (array $row): array => [$row['currency'] => $row]);

    expect($byCurrency->keys()->sort()->values()->all())->toBe(['MYR', 'USD'])
        ->and($byCurrency['USD']['commission_minor'])->toBe(1000)
        ->and($byCurrency['MYR']['commission_minor'])->toBe(9400)
        ->and($topAffiliates[0]['currency'])->toBe('MYR');

    $trend = $service->getConversionTrend($startDate, $endDate);

    expect(collect($trend)->pluck('currency')->sort()->values()->all())->toBe(['MYR', 'USD']);

    $affiliateSummary = $service->affiliateSummary($this->affiliate->getKey());

    expect($affiliateSummary['totals'])->toMatchArray([
        'revenue_minor' => 20000,
        'commission_minor' => 3000,
        'conversions' => 2,
        'ltv_minor' => 10000,
        'currency' => 'USD',
        'converted' => true,
    ])->and($affiliateSummary['totals']['by_currency'])->toHaveKeys(['USD', 'MYR']);
});

test('traffic reporting excludes attribution references belonging to another affiliate', function (): void {
    $other = Affiliate::create([
        'code' => 'REPORT-OTHER',
        'name' => 'Other affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 100,
        'currency' => 'USD',
    ]);

    $attribution = AffiliateAttribution::create([
        'affiliate_id' => $other->id,
        'affiliate_code' => $other->code,
        'source' => 'foreign-source',
        'campaign' => 'foreign-campaign',
    ]);

    AffiliateConversion::create([
        'affiliate_id' => $this->affiliate->id,
        'affiliate_code' => $this->affiliate->code,
        'affiliate_attribution_id' => $attribution->id,
        'value_minor' => 1000,
        'commission_minor' => 100,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => now(),
    ]);

    $report = app(ReportingApi::class);
    expect($report->affiliateSummary($this->affiliate->id)['utm'])->toBe(['sources' => [], 'campaigns' => []])
        ->and($report->getTrafficSources(now()->subDay(), now()->addDay()))->toBe(['sources' => [], 'campaigns' => []]);
});

test('affiliate report never displays an unlabelled partial converted valuation', function (): void {
    $occurredAt = now()->subDay()->startOfHour();
    config(['affiliates.currency.default' => 'USD']);
    (new ExchangeRateSettings(['base' => 'USD', 'rates' => ['MYR' => 1], 'history' => [$occurredAt->toDateString() => ['MYR' => 1]]]))->save();

    foreach (['USD', 'MYR'] as $currency) {
        AffiliateConversion::create([
            'affiliate_id' => $this->affiliate->getKey(),
            'affiliate_code' => $this->affiliate->code,
            'external_reference' => 'PARTIAL-' . $currency,
            'value_minor' => 1,
            'commission_minor' => PHP_INT_MAX,
            'commission_currency' => $currency,
            'status' => ApprovedConversion::class,
            'occurred_at' => $occurredAt,
        ]);
    }

    $summary = app(ReportingApi::class)->getSummary($occurredAt->copy()->subHour(), $occurredAt->copy()->addHour());

    expect($summary['revenue_minor'])->toBeNull()
        ->and($summary['commission_minor'])->toBeNull()
        ->and($summary['converted'])->toBeFalse()
        ->and($summary['conversion'])->toBeNull()
        ->and($summary['valuation_failures'])->toBe(['commission' => 'numeric_limit'])
        ->and($summary['by_currency']['USD']['commission_minor'])->toBe(PHP_INT_MAX)
        ->and($summary['by_currency']['MYR']['commission_minor'])->toBe(PHP_INT_MAX);
});

test('cart touchpoints carry current pseudonymized fraud evidence', function (): void {
    config(['affiliates.tracking.fingerprint.enabled' => true]);
    app(CartAttribution::class)->attach($this->affiliate->id, $this->cart, [
        'source' => 'test-cart',
        'user_agent' => 'Test browser',
        'ip_address' => '192.0.2.11',
    ]);

    $touch = AffiliateTouchpoint::query()->where('source', 'test-cart')->sole();
    expect($touch->touchpoint_type)->toBe('cart')
        ->and($touch->ip_address)->toBe(IpHasher::hash('192.0.2.11'))
        ->and($touch->user_agent)->toBe('Test browser')
        ->and($touch->fingerprint)->toBe(hash_hmac('sha256', 'Test browser|192.0.2.11', (string) (config('affiliates.security.ip_hash_key') ?? config('app.key'))));
});
