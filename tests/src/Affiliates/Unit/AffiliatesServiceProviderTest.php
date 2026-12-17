<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\AffiliateNetworkServiceProvider;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\NetworkOrderCommissionPipeline;
use AIArmada\Affiliates\AffiliatesServiceProvider;
use AIArmada\Affiliates\Events\AffiliateConversionRecorded;
use AIArmada\Affiliates\Events\AffiliateProgramJoined;
use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Listeners\SynchronizeAffiliateLinkClicks;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Listeners\VoucherIntegrationRegistrar;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Middleware\CaptureAffiliateReferralFromPath;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Middleware\HydratePublicAffiliateReferralContext;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Middleware\TrackAffiliateCookie;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionTemplate;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Conversions\Api\OrderCommissionPipeline;
use AIArmada\Affiliates\Features\Conversions\EntryPoints\Listeners\RecordCommissionForOrder;
use AIArmada\Affiliates\Features\Conversions\EntryPoints\Listeners\ReverseLinesForOrderRefund;
use AIArmada\Affiliates\Features\Conversions\EntryPoints\Listeners\RunOrderCommissionPipeline;
use AIArmada\Affiliates\Features\Conversions\FeatureServiceProvider as ConversionsFeatureServiceProvider;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\EntryPoints\Listeners\AutoApproveOpenAffiliate;
use AIArmada\Affiliates\Features\Identity\EntryPoints\Listeners\NotifyConversionRecorded;
use AIArmada\Affiliates\Features\Identity\EntryPoints\Listeners\NotifyProgramJoined;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutEvent;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutHold;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutMethod;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramCreative;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramTier;
use AIArmada\Affiliates\Features\Reporting\Models\AffiliateDailyStat;
use AIArmada\Affiliates\Features\Support\Models\AffiliateSupportMessage;
use AIArmada\Affiliates\Features\Support\Models\AffiliateSupportTicket;
use AIArmada\Affiliates\Features\Tax\Models\AffiliateTaxDocument;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateRank;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateRankHistory;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateUpline;
use AIArmada\Cart\Cart;
use AIArmada\Cart\Conditions\ConditionProviderRegistry;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Links\Events\LinkClicked;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Events\OrderRefundRecorded;
use AIArmada\Orders\Models\Order;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Event;

afterEach(function (): void {
    Mockery::close();
});

it('registers every canonical affiliate morph alias during application boot', function (): void {
    $expected = [
        'affiliate' => Affiliate::class,
        'affiliate_attribution' => AffiliateAttribution::class,
        'affiliate_balance' => AffiliateBalance::class,
        'affiliate_commission_promotion' => AffiliateCommissionPromotion::class,
        'affiliate_commission_rule' => AffiliateCommissionRule::class,
        'affiliate_commission_template' => AffiliateCommissionTemplate::class,
        'affiliate_conversion' => AffiliateConversion::class,
        'affiliate_daily_stat' => AffiliateDailyStat::class,
        'affiliate_fraud_signal' => AffiliateFraudSignal::class,
        'affiliate_link' => AffiliateLink::class,
        'affiliate_upline' => AffiliateUpline::class,
        'affiliate_payout' => AffiliatePayout::class,
        'affiliate_payout_event' => AffiliatePayoutEvent::class,
        'affiliate_payout_hold' => AffiliatePayoutHold::class,
        'affiliate_payout_method' => AffiliatePayoutMethod::class,
        'affiliate_program' => AffiliateProgram::class,
        'affiliate_program_creative' => AffiliateProgramCreative::class,
        'affiliate_program_membership' => AffiliateProgramMembership::class,
        'affiliate_program_tier' => AffiliateProgramTier::class,
        'affiliate_rank' => AffiliateRank::class,
        'affiliate_rank_history' => AffiliateRankHistory::class,
        'affiliate_support_message' => AffiliateSupportMessage::class,
        'affiliate_support_ticket' => AffiliateSupportTicket::class,
        'affiliate_tax_document' => AffiliateTaxDocument::class,
        'affiliate_touchpoint' => AffiliateTouchpoint::class,
        'affiliate_volume_tier' => AffiliateVolumeTier::class,
    ];

    foreach ($expected as $alias => $model) {
        expect(Relation::getMorphedModel($alias))->toBe($model);
    }
});

it('registers voucher and cart-condition integrations when their features are enabled', function (): void {
    config()->set('affiliates.features.cart_integration.enabled', true);
    config()->set('affiliates.features.voucher_integration.enabled', true);
    config()->set('affiliates.features.commission_tracking.enabled', false);
    config()->set('affiliates.cookies.enabled', false);
    $voucherRegistrar = new class
    {
        public int $calls = 0;

        public function register(): void
        {
            $this->calls += 1;
        }
    };
    app()->instance(VoucherIntegrationRegistrar::class, $voucherRegistrar);

    $registry = new class
    {
        public int $calls = 0;

        public function register(string $provider): void
        {
            $this->calls += 1;
        }
    };
    app()->instance(ConditionProviderRegistry::class, $registry);

    $provider = new AffiliatesServiceProvider(app());
    $provider->packageBooted();

    expect($voucherRegistrar->calls)->toBe(1)
        ->and($registry->calls)->toBe(1);
});

it('skips cart and voucher integrations when their features are disabled', function (): void {
    config()->set('affiliates.features.cart_integration.enabled', false);
    config()->set('affiliates.features.voucher_integration.enabled', false);
    config()->set('affiliates.features.commission_tracking.enabled', false);
    config()->set('affiliates.cookies.enabled', false);
    $voucherRegistrar = new class
    {
        public int $calls = 0;

        public function register(): void
        {
            $this->calls += 1;
        }
    };
    app()->instance(VoucherIntegrationRegistrar::class, $voucherRegistrar);

    $registry = new class
    {
        public int $calls = 0;

        public function register(string $provider): void
        {
            $this->calls += 1;
        }
    };
    app()->instance(ConditionProviderRegistry::class, $registry);

    $provider = new AffiliatesServiceProvider(app());
    $provider->packageBooted();

    expect($voucherRegistrar->calls)->toBe(0)
        ->and($registry->calls)->toBe(0);
});

it('registers exactly one affiliate link click listener through the application boot lifecycle', function (): void {
    $listeners = Event::getRawListeners()[LinkClicked::class] ?? [];

    expect(array_values(array_filter(
        $listeners,
        static fn (mixed $listener): bool => $listener === SynchronizeAffiliateLinkClicks::class,
    )))->toHaveCount(1);
});

it('registers the commission listener only when commission tracking is enabled', function (): void {
    config()->set('affiliates.features.cart_integration.enabled', false);
    config()->set('affiliates.features.voucher_integration.enabled', false);
    config()->set('affiliates.features.commission_tracking.enabled', true);
    config()->set('affiliates.cookies.enabled', false);

    Event::shouldReceive('listen')
        ->once()
        ->with(CommissionAttributionRequired::class, RunOrderCommissionPipeline::class);
    Event::shouldReceive('listen')
        ->once()
        ->with(OrderRefundRecorded::class, ReverseLinesForOrderRefund::class);
    Event::shouldReceive('listen')
        ->once()
        ->with(AffiliateProgramJoined::class, NotifyProgramJoined::class);
    Event::shouldReceive('listen')
        ->once()
        ->with(AffiliateConversionRecorded::class, NotifyConversionRecorded::class);
    Event::shouldReceive('listen')
        ->once()
        ->with(AffiliateConversionRecorded::class, AutoApproveOpenAffiliate::class);

    $provider = new AffiliatesServiceProvider(app());
    $provider->packageBooted();
    (new ConversionsFeatureServiceProvider(app()))->boot();
});

it('does not register the commission listener when commission tracking is disabled', function (): void {
    config()->set('affiliates.features.cart_integration.enabled', false);
    config()->set('affiliates.features.voucher_integration.enabled', false);
    config()->set('affiliates.features.commission_tracking.enabled', false);
    config()->set('affiliates.cookies.enabled', false);

    Event::shouldReceive('listen')
        ->once()
        ->with(AffiliateProgramJoined::class, NotifyProgramJoined::class);
    Event::shouldReceive('listen')
        ->once()
        ->with(AffiliateConversionRecorded::class, NotifyConversionRecorded::class);
    Event::shouldReceive('listen')
        ->once()
        ->with(AffiliateConversionRecorded::class, AutoApproveOpenAffiliate::class);

    $provider = new AffiliatesServiceProvider(app());
    $provider->packageBooted();
    (new ConversionsFeatureServiceProvider(app()))->boot();
});

it('registers one engine conversion listener across affiliate-network checkout gates', function (): void {
    config()->set('affiliate-network.checkout.enabled', false);
    config()->set('affiliates.features.cart_integration.enabled', false);
    config()->set('affiliates.features.voucher_integration.enabled', false);
    config()->set('affiliates.cookies.enabled', false);
    config()->set('affiliates.public_pages.enabled', false);

    app()->register(AffiliateNetworkServiceProvider::class);
    app()->bind(OrderCommissionPipeline::class, fn (): OrderCommissionPipeline => new NetworkOrderCommissionPipeline(app(RecordCommissionForOrder::class)));

    $cases = [
        ['checkout' => false, 'listen' => true, 'tracking' => true, 'expected' => 1],
        ['checkout' => true, 'listen' => true, 'tracking' => true, 'expected' => 1],
        ['checkout' => true, 'listen' => false, 'tracking' => true, 'expected' => 1],
        ['checkout' => true, 'listen' => true, 'tracking' => false, 'expected' => 0],
    ];

    foreach ($cases as $case) {
        Event::forget(CommissionAttributionRequired::class);
        config()->set('affiliate-network.checkout.enabled', $case['checkout']);
        config()->set('affiliate-network.checkout.listen_for_orders', $case['listen']);
        config()->set('affiliates.features.commission_tracking.enabled', $case['tracking']);

        (new ConversionsFeatureServiceProvider(app()))->boot();

        $listeners = Event::getRawListeners()[CommissionAttributionRequired::class] ?? [];
        $engineListeners = array_values(array_filter(
            $listeners,
            static fn (mixed $listener): bool => $listener === RunOrderCommissionPipeline::class,
        ));

        expect($engineListeners)->toHaveCount($case['expected']);

        if ($case['tracking'] === false) {
            continue;
        }

        $affiliate = createTestAffiliate();
        $cart = new Cart(new InMemoryStorage, 'w1-cart-' . uniqid(), events: null, eventsEnabled: false);
        $cart->add('w1-item-' . uniqid(), 'Commission item', 10000, 1);
        app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart);

        $cartManager = mock(CartManagerInterface::class);
        $cartManager->shouldReceive('getById')->once()->with($cart->getId())->andReturn($cart);
        app()->instance(CartManagerInterface::class, $cartManager);

        $order = Order::factory()->paid()->create([
            'metadata' => ['cart_id' => $cart->getId()],
        ]);

        event(new CommissionAttributionRequired($order));

        expect(AffiliateConversion::query()->where('affiliate_id', $affiliate->getKey())->count())
            ->toBe($case['expected']);
    }
});

it('registers public-page referral middleware on the bound kernel and router when enabled', function (): void {
    config()->set('affiliates.features.cart_integration.enabled', false);
    config()->set('affiliates.features.voucher_integration.enabled', false);
    config()->set('affiliates.features.commission_tracking.enabled', false);
    config()->set('affiliates.cookies.enabled', false);
    config()->set('affiliates.public_pages.enabled', true);
    config()->set('affiliates.public_pages.auto_register_middleware', true);

    $provider = new AffiliatesServiceProvider(app());
    $provider->packageBooted();

    $router = app('router');
    $kernel = app(Kernel::class);

    expect($router->getMiddleware()['affiliates.public_context'] ?? null)
        ->toBe(HydratePublicAffiliateReferralContext::class)
        ->and($kernel->getMiddlewareGroups()['web'] ?? [])->toContain(HydratePublicAffiliateReferralContext::class)
        ->and($router->getMiddlewareGroups()['web'] ?? [])->toContain(HydratePublicAffiliateReferralContext::class);
});

it('runs path capture after framework prerequisites but before routing', function (): void {
    config()->set('affiliates.features.cart_integration.enabled', false);
    config()->set('affiliates.features.voucher_integration.enabled', false);
    config()->set('affiliates.features.commission_tracking.enabled', false);
    config()->set('affiliates.cookies.enabled', false);
    config()->set('affiliates.public_pages.enabled', true);
    config()->set('affiliates.public_pages.auto_register_middleware', true);

    $provider = new AffiliatesServiceProvider(app());
    $provider->packageBooted();

    $global = app(Kernel::class)->getGlobalMiddleware();

    $capture = array_search(CaptureAffiliateReferralFromPath::class, $global, true);
    $proxies = array_search(TrustProxies::class, $global, true);
    $maintenance = array_search(PreventRequestsDuringMaintenance::class, $global, true);

    expect($capture)->not->toBeFalse()
        ->and($proxies)->not->toBeFalse()
        ->and($maintenance)->not->toBeFalse()
        ->and($capture)->toBeGreaterThan($proxies)
        ->and($capture)->toBeGreaterThan($maintenance);
});

it('runs path capture before the affiliate cookie tracker', function (): void {
    config()->set('affiliates.features.cart_integration.enabled', false);
    config()->set('affiliates.features.voucher_integration.enabled', false);
    config()->set('affiliates.features.commission_tracking.enabled', false);
    config()->set('affiliates.cookies.enabled', true);
    config()->set('affiliates.cookies.auto_register_middleware', true);
    config()->set('affiliates.public_pages.enabled', true);
    config()->set('affiliates.public_pages.auto_register_middleware', true);

    $provider = new AffiliatesServiceProvider(app());
    $provider->packageBooted();

    $global = app(Kernel::class)->getGlobalMiddleware();

    $capture = array_search(CaptureAffiliateReferralFromPath::class, $global, true);
    $tracker = array_search(TrackAffiliateCookie::class, $global, true);

    expect($capture)->not->toBeFalse()
        ->and($tracker)->not->toBeFalse()
        ->and($tracker)->toBeGreaterThan($capture);
});
