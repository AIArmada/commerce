<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\NetworkPostbackGateway;
use AIArmada\Affiliates\Features\Merchant\Api\MerchantReferralReader;
use AIArmada\Affiliates\Features\Merchant\EntryPoints\Jobs\ReportNetworkConversionJob;
use AIArmada\Affiliates\Features\Merchant\EntryPoints\Middleware\CaptureNetworkReferral;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function merchantRequest(array $query): Request
{
    $request = Request::create('/checkout', 'GET', $query);
    $request->setLaravelSession(app('session.store'));

    return $request;
}

function configureMerchant(): void
{
    config()->set('affiliates.merchant.network_url', 'https://network.example');
    config()->set('affiliates.merchant.site', 'merchant.example');
    config()->set('affiliates.merchant.token', 'site-secret');
    config()->set('affiliates.merchant.prefix', 'api/affiliate-network');
}

describe('NetworkPostbackGateway extended payloads', function (): void {
    test('reports coupon-only conversions with sub ids and an event type', function (): void {
        configureMerchant();
        Http::fake(['*' => Http::response(['ok' => true, 'duplicate' => false], 200)]);

        $result = app(NetworkPostbackGateway::class)->report(
            linkCode: '',
            externalReference: 'COUPON-ORDER-1',
            revenueMinor: 12500,
            networkClickedAt: CarbonImmutable::parse('2026-10-17T01:00:00+00:00'),
            occurredAt: CarbonImmutable::parse('2026-10-17T01:01:00+00:00'),
            currency: 'MYR',
            couponCode: 'SPRING10',
            eventType: 'subscription',
            subIds: ['sub1' => 'creator-a', 'sub2' => 'stories'],
            country: 'MY',
            channel: 'social',
            device: 'mobile',
        );

        expect($result->ok)->toBeTrue();

        Http::assertSent(static function ($request): bool {
            $data = $request->data();

            return $request['link_code'] === null
                && $request['coupon_code'] === 'SPRING10'
                && $request['event_type'] === 'subscription'
                && $request['sub_id'] === 'creator-a'
                && $request['sub_id_2'] === 'stories'
                && $request['country'] === 'MY'
                && $request['channel'] === 'social'
                && $request['device'] === 'mobile'
                && ! array_key_exists('sub_id_3', $data);
        });
    });

    test('adjusts a conversion with a new revenue value', function (): void {
        configureMerchant();
        Http::fake(['*' => Http::response(['ok' => true, 'conversion' => ['status' => 'posted']], 200)]);

        $result = app(NetworkPostbackGateway::class)->adjustConversion(
            linkCode: 'link123',
            externalReference: 'ORDER-9',
            adjustmentReference: 'ADJ-1',
            newRevenueMinor: 5000,
            reason: 'partial refund',
        );

        expect($result->ok)->toBeTrue()
            ->and($result->legStatus)->toBe('posted')
            ->and($result->body['conversion']['status'])->toBe('posted');

        Http::assertSent(static function ($request): bool {
            return $request->url() === 'https://network.example/api/affiliate-network/conversions/adjust'
                && $request['adjustment_reference'] === 'ADJ-1'
                && $request['new_revenue_minor'] === 5000
                && $request['reason'] === 'partial refund'
                && ! array_key_exists('delta_revenue_minor', $request->data());
        });
    });

    test('voids a coupon-only conversion without a link code', function (): void {
        configureMerchant();
        Http::fake(['*' => Http::response(['ok' => true, 'duplicate' => false, 'conversion' => ['status' => 'reversed']], 200)]);

        $result = app(NetworkPostbackGateway::class)->voidConversion(
            linkCode: '',
            externalReference: 'COUPON-VOID-1',
            couponCode: 'SPRING10',
            eventType: 'subscription',
        );

        expect($result->ok)->toBeTrue()
            ->and($result->legStatus)->toBe('reversed')
            ->and($result->duplicate)->toBeFalse();

        Http::assertSent(static function ($request): bool {
            $data = $request->data();

            return $request->url() === 'https://network.example/api/affiliate-network/conversions/void'
                && $request['coupon_code'] === 'SPRING10'
                && $request['event_type'] === 'subscription'
                && array_key_exists('reason', $data)
                && $data['reason'] === null
                && ! array_key_exists('link_code', $data);
        });
    });

    test('refuses to report when neither a link nor a coupon is supplied', function (): void {
        configureMerchant();

        $result = app(NetworkPostbackGateway::class)->report(
            linkCode: '',
            externalReference: 'NO-ATTRIBUTION',
            revenueMinor: 1000,
            networkClickedAt: CarbonImmutable::now(),
            occurredAt: CarbonImmutable::now(),
        );

        expect($result->ok)->toBeFalse()
            ->and($result->error)->toBe('no network attribution');
    });
});

describe('Merchant SDK integration helpers', function (): void {
    test('registers the middleware alias and reads and clears typed referral context', function (): void {
        expect(app('router')->getMiddleware()['affiliates.network_referral'])->toBe(CaptureNetworkReferral::class);

        $clickId = (string) Str::uuid();
        $request = merchantRequest(['anl' => 'link123', 'an_click' => $clickId, 'sub1' => 'alpha', 'sub3' => 'gamma']);
        app(CaptureNetworkReferral::class)->handle($request, static fn ($req) => response('ok'));
        $reader = app(MerchantReferralReader::class);
        $context = $reader->read($request->session());

        expect($context?->linkCode)->toBe('link123')
            ->and($context?->clickedAt)->toBeInstanceOf(CarbonImmutable::class)
            ->and($context?->clickId)->toBe($clickId)
            ->and($context?->subIds)->toBe(['sub1' => 'alpha', 'sub3' => 'gamma']);

        $reader->clear($request->session());

        expect($reader->read($request->session()))->toBeNull()
            ->and($request->session()->has('affiliate_network.link_code_sub_ids'))->toBeFalse()
            ->and($request->session()->has('affiliate_network.link_code_click_id'))->toBeFalse();
    });

    test('queued reports throw for transient server failures', function (): void {
        configureMerchant();
        Http::fake(['*' => Http::response(['message' => 'unavailable'], 503)]);

        $job = new ReportNetworkConversionJob('link123', 'QUEUED-1', 1000, CarbonImmutable::now(), CarbonImmutable::now());
        expect(fn () => $job->handle(app(NetworkPostbackGateway::class)))->toThrow(RuntimeException::class);
    });

    test('queued offline recovery retries the unchanged commercial reference on temporary rejection', function (int $status): void {
        configureMerchant();
        Http::fakeSequence()->push(['message' => 'retry later'], $status)->push(['ok' => true, 'duplicate' => true], 200);

        $at = CarbonImmutable::parse('2026-10-17T01:00:00+00:00');
        $job = new ReportNetworkConversionJob('link123', 'OFFLINE-REPLAY', 1000, $at, $at->addMinute(), eventType: 'service_paid', networkClickId: (string) Str::uuid());

        expect(fn () => $job->handle(app(NetworkPostbackGateway::class)))->toThrow(RuntimeException::class);
        $job->handle(app(NetworkPostbackGateway::class));

        Http::assertSentCount(2);
        $requests = Http::recorded();
        expect($requests[0][0]->data())->toBe($requests[1][0]->data());
    })->with([408, 425, 429, 503]);

    test('queued reports fail permanently for client validation failures', function (): void {
        configureMerchant();
        Http::fake(['*' => Http::response(['message' => 'invalid'], 422)]);

        $job = (new ReportNetworkConversionJob('link123', 'QUEUED-2', 1000, CarbonImmutable::now(), CarbonImmutable::now()))->withFakeQueueInteractions();
        $job->handle(app(NetworkPostbackGateway::class));

        $job->assertFailed();
        Http::assertSentCount(1);
    });
});

describe('CaptureNetworkReferral sub id capture', function (): void {
    test('captures bounded sub ids into the session', function (): void {
        $request = merchantRequest(['anl' => 'link123', 'sub1' => 'alpha', 'sub2' => 'beta', 'sub3' => 'gamma']);

        app(CaptureNetworkReferral::class)->handle($request, static fn ($req) => response('ok'));

        expect($request->session()->get('affiliate_network.link_code_sub_ids'))->toBe([
            'sub1' => 'alpha',
            'sub2' => 'beta',
            'sub3' => 'gamma',
        ]);
    });

    test('drops sub ids that exceed the length bound', function (): void {
        $request = merchantRequest(['anl' => 'link123', 'sub1' => str_repeat('a', 256), 'sub2' => 'ok']);

        app(CaptureNetworkReferral::class)->handle($request, static fn ($req) => response('ok'));

        expect($request->session()->get('affiliate_network.link_code_sub_ids'))->toBe(['sub2' => 'ok']);
    });
    test('new referrals replace old sub ids and unrelated query parameters cannot overwrite attribution', function (): void {
        $request = merchantRequest(['anl' => 'link123', 'sub1' => 'old']);
        app(CaptureNetworkReferral::class)->handle($request, static fn ($req) => response('ok'));

        $next = merchantRequest(['sub1' => 'forged']);
        app(CaptureNetworkReferral::class)->handle($next, static fn ($req) => response('ok'));
        expect($next->session()->get('affiliate_network.link_code_sub_ids'))->toBe(['sub1' => 'old']);

        $fresh = merchantRequest(['anl' => 'link456']);
        app(CaptureNetworkReferral::class)->handle($fresh, static fn ($req) => response('ok'));
        expect($fresh->session()->get('affiliate_network.link_code'))->toBe('link456')
            ->and($fresh->session()->get('affiliate_network.link_code_sub_ids'))->toBe([]);
    });
});

test('queued managed reports retain the recorded click identifier', function (): void {
    configureMerchant();
    Http::fake(['*' => Http::response(['ok' => true], 200)]);
    $clickId = (string) Str::uuid();
    $job = new ReportNetworkConversionJob('link123', 'CLICK-EVIDENCE', 1000, CarbonImmutable::now(), CarbonImmutable::now(), networkClickId: $clickId);
    $job->handle(app(NetworkPostbackGateway::class));

    Http::assertSent(static fn ($request): bool => $request['network_click_id'] === $clickId);
});
