<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\NetworkOrderCommissionPipeline;
use AIArmada\AffiliateNetwork\Events\NetworkConversionRecorded;
use AIArmada\AffiliateNetwork\Exceptions\CommercialEventConflict;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\CreateOfferLink;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ConfirmConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\SupersedeConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\FinalizeNetworkAttribution;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\RecordProvisionalNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\AffiliateNetwork\Platform\AttributionCookie;
use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Conversions\Actions\RecordAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Api\OrderCommissionPipeline;
use AIArmada\Affiliates\Features\Conversions\EntryPoints\Listeners\RunOrderCommissionPipeline;
use AIArmada\Affiliates\Features\Conversions\FeatureServiceProvider as ConversionsFeatureServiceProvider;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Cart\Cart;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Models\Link;
use AIArmada\Links\Models\LinkClick;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

function decisionRecordedClick(AffiliateOfferLink $link, string $clickedAt): LinkClick
{
    $tracked = Link::query()->withoutOwnerScope()->findOrFail($link->link_id);
    $owner = OwnerContext::fromTypeAndIdOrFail($tracked->owner_type, $tracked->owner_id);

    return OwnerContext::withOwner($owner, fn (): LinkClick => LinkClick::create([
        'link_id' => $tracked->id,
        'subject_type' => $tracked->subject_type,
        'subject_id' => $tracked->subject_id,
        'owner_type' => $tracked->owner_type,
        'owner_id' => $tracked->owner_id,
        'occurred_at' => CarbonImmutable::parse($clickedAt),
        'is_bot' => false,
    ]));
}

function decisionAttributionRequest(string $cookieName, AffiliateOfferLink $link, ?string $clickedAt = null): void
{
    $clickedAt ??= now()->toIso8601String();
    $click = decisionRecordedClick($link, $clickedAt);
    $value = AttributionCookie::encode([
        'code' => $link->link->slug,
        'affiliate_id' => $link->affiliate_id,
        'offer_id' => $link->offer_id,
        'clicked_at' => $clickedAt,
        'click_id' => $click->id,
    ]);

    app()->instance('request', Request::create('/', 'GET', [], [$cookieName => $value]));
}

/** @return array<string, mixed> */
function decisionNetworkAttributionSnapshot(AffiliateOfferLink $link, string $clickedAt): array
{
    $click = decisionRecordedClick($link, $clickedAt);

    return AttributionCookie::sign([
        'link_code' => (string) $link->trackedSlug(),
        'affiliate_id' => (string) $link->affiliate_id,
        'offer_id' => (string) $link->offer_id,
        'site_id' => $link->site_id,
        'clicked_at' => $clickedAt,
        'click_id' => $click->id,
        'sub1' => null,
        'sub2' => null,
        'sub3' => null,
    ]);
}

describe('attribution decision', function (): void {
    beforeEach(function (): void {
        config(['affiliate-network.checkout.enabled' => true]);
        app()->instance(CartManagerInterface::class, mock(CartManagerInterface::class));

        $this->site = AffiliateSite::factory()->verified()->create();
        $this->offer = AffiliateOffer::factory()->published()->autoApprove()->forSite($this->site)->create();
        $this->affiliate = createTestAffiliate();
        manageNetworkOffer($this->offer, $this->affiliate);
        $this->link = app(CreateOfferLink::class)->execute((string) $this->offer->getKey(), (string) $this->affiliate->getKey());
    });

    test('provisional records a leg and stamps the touch once', function (): void {
        decisionAttributionRequest('affiliate_network_link', $this->link);

        $order = Order::factory()->paid()->create();
        $listener = app(RecordProvisionalNetworkConversion::class);

        $listener->handle(new CommissionAttributionRequired($order));
        $listener->handle(new CommissionAttributionRequired($order->fresh()));

        $metadata = $order->fresh()->metadata;

        expect($this->link->fresh()->conversions)->toBe(1)
            ->and($metadata['network_attribution']['link_id'])->toBe($this->link->id)
            ->and($metadata['network_touch_at'])->not->toBeNull()
            ->and(NetworkConversionLeg::query()->count())->toBe(1)
            ->and(NetworkConversionLeg::query()->first()->status)->toBe(LegStatus::Provisional);
    });

    test('provisional abstains without a cookie', function (): void {
        $order = Order::factory()->paid()->create();

        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        $metadata = $order->fresh()->metadata;

        expect($metadata['network_touch_at'])->toBeNull()
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and($this->link->fresh()->conversions)->toBe(0);
    });

    test('profile-less network touch abstains and lets the engine decide', function (): void {
        config([
            'affiliate-network.owner.enabled' => false,
            'affiliates.owner.enabled' => false,
            'orders.owner.enabled' => false,
        ]);

        $owner = User::query()->create([
            'name' => 'Profileless Network Creator',
            'email' => 'profileless-network-' . uniqid() . '@example.com',
            'password' => 'secret',
        ]);
        $site = AffiliateSite::factory()->verified()->create([
            'domain' => 'profileless-network.example',
        ]);
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create();
        $profilelessLink = AffiliateOfferLink::factory()
            ->forOffer($offer)
            ->forAffiliateId((string) $owner->getKey())
            ->create();

        config([
            'affiliate-network.owner.enabled' => true,
            'affiliates.owner.enabled' => true,
            'affiliates.tracking.block_self_referral' => false,
            'orders.owner.enabled' => true,
        ]);

        [$cartId, $cart] = OwnerContext::withOwner($owner, function () use ($owner): array {
            $engineAffiliate = Affiliate::forceCreate([
                'code' => 'PROFILELESS-ENGINE-' . uniqid(),
                'name' => 'Profileless Touch Engine Affiliate',
                'status' => 'active',
                'commission_type' => 'percentage',
                'commission_rate' => 1000,
                'currency' => 'MYR',
                'owner_type' => $owner->getMorphClass(),
                'owner_id' => (string) $owner->getKey(),
            ]);
            $cart = new Cart(new InMemoryStorage, 'profileless-cart-' . uniqid(), events: null, eventsEnabled: false);
            app(CartAttribution::class)->attach((string) $engineAffiliate->getKey(), $cart);
            $cart->add('profileless-network-item', 'Order item', 10.00, 1);

            AffiliateAttribution::query()
                ->where('cart_identifier', $cart->getIdentifier())
                ->update(['last_referred_at' => now()]);

            return [$cart->getId(), $cart];
        });

        $cartManager = mock(CartManagerInterface::class);
        $cartManager->shouldReceive('getById')->once()->with($cartId)->andReturn($cart);
        app()->instance(CartManagerInterface::class, $cartManager);
        $engineTouch = OwnerContext::withOwner($owner, fn () => app(RecordAffiliateConversion::class)
            ->attributionTouchFor($cart));

        expect($engineTouch)->not->toBeNull();

        $networkTouch = now()->subMinute()->toIso8601String();
        $order = OwnerContext::withOwner($owner, fn (): Order => Order::factory()->paid()->create([
            'order_number' => 'PROFILELESS-NETWORK-ORDER',
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
            'metadata' => [
                'cart_id' => $cartId,
                'network_attribution' => decisionNetworkAttributionSnapshot($profilelessLink, $networkTouch),
            ],
        ]));

        config(['affiliate-network.checkout.enabled' => true]);
        Event::forget(CommissionAttributionRequired::class);
        (new ConversionsFeatureServiceProvider(app()))->boot();
        OwnerContext::withOwner($owner, fn () => event(new CommissionAttributionRequired($order)));

        $metadata = OwnerContext::withOwner($owner, fn (): array => $order->fresh()->metadata);

        expect($metadata['network_touch_at'])->toBeNull()
            ->and($metadata['attribution_winner'])->toBe('engine')
            ->and($metadata['engine_touch_at'])->not->toBeNull()
            ->and(OwnerContext::withOwner(null, fn (): bool => NetworkConversionLeg::query()->withoutOwnerScope()->exists()))
            ->toBeFalse()
            ->and(OwnerContext::withOwner($owner, fn (): int => AffiliateConversion::query()->count()))
            ->toBe(1);
    });

    test('replayed order uses its durable network snapshot without request cookies', function (): void {
        $clickedAt = now()->subHour()->toIso8601String();
        app()->instance('request', Request::create('/orders/replay', 'GET'));

        $order = Order::factory()->paid()->create([
            'metadata' => [
                'network_attribution' => decisionNetworkAttributionSnapshot($this->link, $clickedAt),
            ],
        ]);

        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        $provisional = NetworkConversionLeg::query()->sole();
        $metadata = $order->fresh()->metadata;
        $metadata['engine_touch_at'] = null;
        $metadata['attribution_winner'] = 'network';
        $metadata['attribution_decision_reason'] = 'engine_unattributed';
        $order->update(['metadata' => $metadata]);

        app(FinalizeNetworkAttribution::class)->handle(new CommissionAttributionRequired($order->fresh()));

        expect($metadata['network_attribution']['leg_id'])->toBe((string) $provisional->getKey())
            ->and($provisional->fresh()->status)->toBe(LegStatus::Posted)
            ->and($provisional->fresh()->metadata['fulfilled'])->not->toBeNull();
    });

    test('provisional preserves conversion counters and mismatched revenue', function (): void {
        decisionAttributionRequest('affiliate_network_link', $this->link);

        $order = Order::factory()->paid()->create([
            'currency' => 'MYR',
            'grand_total' => 12345,
        ]);

        $this->link->update(['currency' => 'USD']);

        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        $fresh = $this->link->fresh();

        expect($fresh->conversions)->toBe(1)
            ->and($fresh->revenue)->toBe(12345);
    });

    test('provisional rejects a future click when attribution expiry is disabled', function (): void {
        config(['affiliate-network.checkout.attribution_window_hours' => 0]);
        $clickedAt = now()->addMinutes(6)->toIso8601String();
        app()->instance('request', Request::create('/orders/replay', 'GET'));

        $order = Order::factory()->paid()->create([
            'metadata' => [
                'network_attribution' => decisionNetworkAttributionSnapshot($this->link, $clickedAt),
            ],
        ]);

        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        expect($order->fresh()->metadata['network_touch_at'])->toBeNull()
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and($this->link->fresh()->conversions)->toBe(0);
    });

    test('even a signed snapshot cannot invent canonical click evidence', function (): void {
        $snapshot = decisionNetworkAttributionSnapshot($this->link, now()->subMinute()->toIso8601String());
        $snapshot['click_id'] = (string) Str::uuid();
        $snapshot = AttributionCookie::sign($snapshot);
        app()->instance('request', Request::create('/orders/replay', 'GET'));

        $order = Order::factory()->paid()->create(['metadata' => ['network_attribution' => $snapshot]]);
        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        expect(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and($order->fresh()->metadata['network_touch_at'])->toBeNull();
    });

    test('provisional rejects a durable snapshot with a tampered click time', function (): void {
        $snapshot = decisionNetworkAttributionSnapshot($this->link, now()->subHour()->toIso8601String());
        $snapshot['clicked_at'] = now()->toIso8601String();
        app()->instance('request', Request::create('/orders/replay', 'GET'));

        $order = Order::factory()->paid()->create([
            'metadata' => ['network_attribution' => $snapshot],
        ]);

        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        expect($order->fresh()->metadata['network_touch_at'])->toBeNull()
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and($this->link->fresh()->conversions)->toBe(0);
    });

    test('provisional rejects a durable snapshot with a tampered affiliate id', function (): void {
        $snapshot = decisionNetworkAttributionSnapshot($this->link, now()->subHour()->toIso8601String());
        $replacementAffiliate = createTestAffiliate();
        $snapshot['affiliate_id'] = (string) $replacementAffiliate->getKey();
        expect(fn () => $this->link->update(['affiliate_id' => (string) $replacementAffiliate->getKey()]))->toThrow(LogicException::class);
        $this->link->newQuery()->whereKey($this->link->getKey())->update(['affiliate_id' => (string) $replacementAffiliate->getKey()]);
        app()->instance('request', Request::create('/orders/replay', 'GET'));

        $order = Order::factory()->paid()->create([
            'metadata' => ['network_attribution' => $snapshot],
        ]);

        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        expect($order->fresh()->metadata['network_touch_at'])->toBeNull()
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and($this->link->fresh()->conversions)->toBe(0);
    });

    test('provisional ignores an unsigned durable snapshot', function (): void {
        $snapshot = decisionNetworkAttributionSnapshot($this->link, now()->subHour()->toIso8601String());
        unset($snapshot['signature']);
        app()->instance('request', Request::create('/orders/replay', 'GET'));

        $order = Order::factory()->paid()->create([
            'metadata' => ['network_attribution' => $snapshot],
        ]);

        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        expect($order->fresh()->metadata['network_touch_at'])->toBeNull()
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and($this->link->fresh()->conversions)->toBe(0);
    });

    test('a different paid order cannot reuse a provisional leg pointer', function (): void {
        decisionAttributionRequest('affiliate_network_link', $this->link);
        $order = Order::factory()->paid()->create();
        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));
        $leg = NetworkConversionLeg::query()->sole();

        $metadata = $order->fresh()->metadata;
        $metadata['engine_touch_at'] = null;
        $metadata['attribution_winner'] = 'network';
        $metadata['attribution_decision_reason'] = 'engine_unattributed';
        $other = Order::factory()->paid()->create(['metadata' => $metadata]);

        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($other));
        app(FinalizeNetworkAttribution::class)->handle(new CommissionAttributionRequired($other->fresh()));

        expect($other->fresh()->metadata['network_touch_at'])->toBeNull()
            ->and($leg->fresh()->status)->toBe(LegStatus::Provisional)
            ->and($leg->local_order_id)->toBe((string) $order->getKey());

        $order->update(['metadata' => $metadata]);
        app(FinalizeNetworkAttribution::class)->handle(new CommissionAttributionRequired($order->fresh()));

        expect($leg->fresh()->status)->toBe(LegStatus::Posted);
    });

    test('direct managed posting requires independent source or signed persisted native order evidence', function (): void {
        $clickedAt = now()->subMinute()->toIso8601String();
        $click = decisionRecordedClick($this->link, $clickedAt);
        $order = Order::factory()->paid()->create();
        $post = app(PostConversionLeg::class);

        expect(fn () => $post->execute(
            offerId: $this->offer->id,
            affiliateId: $this->affiliate->id,
            revenueMinor: $order->grand_total,
            currency: $order->currency,
            externalReference: $order->order_number,
            linkId: $this->link->id,
        ))->toThrow(CommercialEventConflict::class, 'Managed conversion requires independently verified source evidence or an eligible native order.');

        $attempt = fn (string $orderId) => $post->execute(
            offerId: $this->offer->id,
            affiliateId: $this->affiliate->id,
            revenueMinor: $order->grand_total,
            currency: $order->currency,
            externalReference: $order->order_number,
            status: LegStatus::Provisional,
            linkId: $this->link->id,
            linkCode: $this->link->trackedSlug(),
            occurredAt: CarbonImmutable::instance($order->paid_at),
            verifiedClickId: $click->id,
            localOrderId: $orderId,
        );

        expect(fn () => $attempt((string) Str::uuid()))->toThrow(CommercialEventConflict::class)
            ->and(fn () => $attempt($order->id))->toThrow(CommercialEventConflict::class)
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and(AffiliateConversion::query()->exists())->toBeFalse()
            ->and($this->link->fresh()->conversions)->toBe(0);
    });

    test('managed provisional transitions cannot override the stored canonical decision', function (): void {
        decisionAttributionRequest('affiliate_network_link', $this->link);
        $order = Order::factory()->paid()->create();
        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));
        $leg = NetworkConversionLeg::query()->sole();
        $balance = $this->site->fresh()->prepaid_balance_minor;
        $confirm = app(ConfirmConversionLeg::class);
        $supersede = app(SupersedeConversionLeg::class);

        expect(fn () => $confirm->execute($leg, ['attribution_winner' => 'network']))->toThrow(CommercialEventConflict::class);

        $metadata = $order->fresh()->metadata;
        $metadata['engine_touch_at'] = $metadata['network_touch_at'];
        $metadata['attribution_winner'] = 'network';
        $metadata['attribution_decision_reason'] = 'network_last_touch';
        $order->update(['metadata' => $metadata]);

        expect(fn () => $confirm->execute($leg))->toThrow(CommercialEventConflict::class)
            ->and($leg->fresh()->status)->toBe(LegStatus::Provisional)
            ->and($this->site->fresh()->prepaid_balance_minor)->toBe($balance)
            ->and(AffiliateConversion::query()->exists())->toBeFalse();

        $metadata['engine_touch_at'] = null;
        $metadata['attribution_decision_reason'] = 'engine_unattributed';
        $order->update(['metadata' => $metadata]);

        expect(fn () => $supersede->execute($leg, 'engine_won'))->toThrow(CommercialEventConflict::class);

        app(FinalizeNetworkAttribution::class)->handle(new CommissionAttributionRequired($order->fresh()));

        expect($leg->fresh()->status)->toBe(LegStatus::Posted)
            ->and($leg->fresh()->metadata['attribution_decision_reason'])->toBe('engine_unattributed')
            ->and($leg->fresh()->metadata['local_attribution_evidence']['engine_touch_at'])->toBeNull()
            ->and(AffiliateConversion::query()->count())->toBe(1);

        $finalized = $leg->fresh();
        expect(fn () => $finalized->update(['metadata' => array_merge($finalized->metadata, ['attribution_winner' => 'engine'])]))->toThrow(LogicException::class)
            ->and($finalized->fresh()->metadata['attribution_winner'])->toBe('network');
    });

    test('full pipeline supersedes the provisional network leg when the engine winner is policy rejected', function (): void {
        $programId = (string) $this->offer->fresh()->managed_program_id;

        $policies = app(ProgramPolicyAdministration::class);
        $versionId = $policies->createDraft($programId, [
            'commission_type' => 'percentage',
            'commission_value' => 2000,
            'require_acceptance' => true,
        ]);
        $policies->activate($versionId, CarbonImmutable::now()->subDay());

        $customerId = (string) Str::uuid();

        app(CustomerAssignmentAdministration::class)->assign(
            (string) $this->affiliate->getKey(),
            $programId,
            User::class,
            $customerId,
            [
                'consent' => [
                    'given_at' => CarbonImmutable::now()->subDay()->toIso8601String(),
                    'source' => 'checkout',
                ],
            ],
        );

        decisionAttributionRequest('affiliate_network_link', $this->link, CarbonImmutable::now()->subHour()->toIso8601String());

        $order = Order::factory()->paid()->create([
            'customer_type' => User::class,
            'customer_id' => $customerId,
            'subtotal' => 10000,
            'grand_total' => 10000,
            'currency' => 'MYR',
            'metadata' => [
                'affiliate_program_id' => $programId,
            ],
        ]);

        event(new CommissionAttributionRequired($order));

        $leg = NetworkConversionLeg::query()->sole();
        $metadata = $order->fresh()->metadata;

        expect($leg->status)->toBe(LegStatus::Superseded)
            ->and($leg->metadata['attribution_winner'] ?? null)->toBe('engine')
            ->and($metadata['attribution_winner'] ?? null)->toBe('engine')
            ->and($metadata['attribution_decision_reason'] ?? null)->toBe('last_touch')
            ->and($metadata['attribution_policy_rejection']['policy_version_id'] ?? null)->toBe($versionId)
            ->and($metadata['attribution_policy_rejection']['affiliate_id'] ?? null)->toBe((string) $this->affiliate->getKey())
            ->and(AffiliateConversion::query()->count())->toBe(0)
            ->and(AffiliatePayout::query()->count())->toBe(0)
            ->and($order->fresh()->isPaid())->toBeTrue();
    });

    test('full pipeline supersedes the network leg when the network winner is policy rejected', function (): void {
        $programId = (string) $this->offer->fresh()->managed_program_id;

        $policies = app(ProgramPolicyAdministration::class);
        $versionId = $policies->createDraft($programId, [
            'commission_type' => 'percentage',
            'commission_value' => 2000,
            'require_acceptance' => true,
        ]);
        $policies->activate($versionId, CarbonImmutable::now()->subDay());

        $customerId = (string) Str::uuid();

        AffiliateCustomerAssignment::query()->forceCreate([
            'affiliate_id' => (string) $this->affiliate->getKey(),
            'program_id' => $programId,
            'customer_type' => User::class,
            'customer_id' => $customerId,
            'status' => 'active',
            'assigned_at' => CarbonImmutable::now()->subHour(),
            'conversions_used' => 0,
            'consent' => [
                'given_at' => CarbonImmutable::now()->subHour()->toIso8601String(),
                'source' => 'checkout',
            ],
        ]);

        decisionAttributionRequest('affiliate_network_link', $this->link, CarbonImmutable::now()->subMinute()->toIso8601String());

        $order = Order::factory()->paid()->create([
            'customer_type' => User::class,
            'customer_id' => $customerId,
            'subtotal' => 10000,
            'grand_total' => 10000,
            'currency' => 'MYR',
            'metadata' => [
                'affiliate_program_id' => $programId,
            ],
        ]);

        event(new CommissionAttributionRequired($order));

        $leg = NetworkConversionLeg::query()->sole();
        $metadata = $order->fresh()->metadata;

        expect($leg->status)->toBe(LegStatus::Superseded)
            ->and($leg->commission_minor)->toBe(0)
            ->and($leg->payout_minor)->toBe(0)
            ->and($leg->metadata['superseded_reason'] ?? null)->toBe('program_policy_acceptance_required')
            ->and($leg->metadata['attribution_policy_rejection']['policy_version_id'] ?? null)->toBe($versionId)
            ->and($metadata['attribution_winner'] ?? null)->toBe('network')
            ->and($metadata['attribution_decision_reason'] ?? null)->toBe('network_last_touch')
            ->and(AffiliateConversion::query()->count())->toBe(0)
            ->and(AffiliatePayout::query()->count())->toBe(0)
            ->and($order->fresh()->isPaid())->toBeTrue();
    });

    test('full pipeline posts the network leg when acceptance precedes the purchase', function (): void {
        $programId = (string) $this->offer->fresh()->managed_program_id;

        $policies = app(ProgramPolicyAdministration::class);
        $versionId = $policies->createDraft($programId, [
            'commission_type' => 'percentage',
            'commission_value' => 2000,
            'require_acceptance' => true,
        ]);
        $policies->activate($versionId, CarbonImmutable::now()->subDay());

        CarbonImmutable::setTestNow(CarbonImmutable::now()->subHour());

        try {
            $policies->accept($programId, $versionId, (string) $this->affiliate->getKey(), (string) $this->affiliate->getKey(), 'portal');
        } finally {
            CarbonImmutable::setTestNow(null);
        }

        $customerId = (string) Str::uuid();

        AffiliateCustomerAssignment::query()->forceCreate([
            'affiliate_id' => (string) $this->affiliate->getKey(),
            'program_id' => $programId,
            'customer_type' => User::class,
            'customer_id' => $customerId,
            'status' => 'active',
            'assigned_at' => CarbonImmutable::now()->subHour(),
            'conversions_used' => 0,
            'consent' => [
                'given_at' => CarbonImmutable::now()->subHour()->toIso8601String(),
                'source' => 'checkout',
            ],
        ]);

        decisionAttributionRequest('affiliate_network_link', $this->link, CarbonImmutable::now()->subMinute()->toIso8601String());

        $order = Order::factory()->paid()->create([
            'customer_type' => User::class,
            'customer_id' => $customerId,
            'subtotal' => 10000,
            'grand_total' => 10000,
            'currency' => 'MYR',
            'metadata' => [
                'affiliate_program_id' => $programId,
            ],
        ]);

        event(new CommissionAttributionRequired($order));

        $leg = NetworkConversionLeg::query()->sole();

        expect($leg->status)->toBe(LegStatus::Posted)
            ->and($leg->commission_minor)->toBe(2000)
            ->and(AffiliateConversion::query()->count())->toBe(1)
            ->and($order->fresh()->metadata['attribution_winner'] ?? null)->toBe('network');
    });

    test('finalizer supersedes the leg when the engine wins', function (): void {
        decisionAttributionRequest('affiliate_network_link', $this->link);

        $order = Order::factory()->paid()->create();
        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        $metadata = $order->fresh()->metadata;
        $metadata['engine_touch_at'] = now()->toIso8601String();
        $metadata['attribution_winner'] = 'engine';
        $metadata['attribution_decision_reason'] = 'last_touch';
        $order->update(['metadata' => $metadata]);

        app(FinalizeNetworkAttribution::class)->handle(new CommissionAttributionRequired($order->fresh()));

        expect(NetworkConversionLeg::query()->first()->status)->toBe(LegStatus::Superseded)
            ->and(NetworkConversionLeg::query()->first()->metadata['attribution_winner'])->toBe('engine')
            ->and(NetworkConversionLeg::query()->first()->metadata['attribution_decision_reason'])->toBe('last_touch');
    });

    test('finalizer confirms and fulfills when the network wins', function (): void {
        decisionAttributionRequest('affiliate_network_link', $this->link);

        $order = Order::factory()->paid()->create();
        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        $metadata = $order->fresh()->metadata;
        $metadata['engine_touch_at'] = now()->subHour()->toIso8601String();
        $metadata['attribution_winner'] = 'network';
        $metadata['attribution_decision_reason'] = 'network_last_touch';
        $order->update(['metadata' => $metadata]);

        config(['affiliate-network.notifications.enabled' => false]);
        $recordedLegId = null;
        Event::listen(NetworkConversionRecorded::class, function (NetworkConversionRecorded $event) use (&$recordedLegId): void {
            $recordedLegId = $event->leg?->id;
        });

        app(FinalizeNetworkAttribution::class)->handle(new CommissionAttributionRequired($order->fresh()));

        $leg = NetworkConversionLeg::query()->first();

        expect($leg->status)->toBe(LegStatus::Posted)
            ->and($leg->metadata['attribution_winner'])->toBe('network')
            ->and($leg->metadata['attribution_decision_reason'])->toBe('network_last_touch')
            ->and($leg->metadata['fulfilled'])->not->toBeNull()
            ->and($recordedLegId)->toBe($leg->getKey());
    });

    test('finalizer emits counter revenue for a currency-mismatched leg', function (): void {
        decisionAttributionRequest('affiliate_network_link', $this->link);
        $this->link->update(['currency' => 'USD']);

        $order = Order::factory()->paid()->create([
            'currency' => 'MYR',
            'grand_total' => 12345,
        ]);
        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        $leg = NetworkConversionLeg::query()->sole();
        $metadata = $order->fresh()->metadata;
        $metadata['engine_touch_at'] = null;
        $metadata['attribution_winner'] = 'network';
        $metadata['attribution_decision_reason'] = 'engine_unattributed';
        $order->update(['metadata' => $metadata]);

        config(['affiliate-network.notifications.enabled' => false]);
        $recordedRevenue = [];
        Event::listen(NetworkConversionRecorded::class, function (NetworkConversionRecorded $event) use (&$recordedRevenue, $leg): void {
            if ($event->leg?->id === (string) $leg->getKey()) {
                $recordedRevenue[] = $event->counterRevenueMinor;
            }
        });

        app(FinalizeNetworkAttribution::class)->handle(new CommissionAttributionRequired($order->fresh()));

        expect($recordedRevenue)->toBe([12345])
            ->and($leg->fresh()->revenue_minor)->toBe(12345);
    });

    test('finalizer resolves and mutates legs in the affiliate creator owner context', function (): void {
        config()->set('affiliate-network.owner.enabled', true);
        config()->set('affiliates.owner.enabled', true);
        config()->set('orders.owner.enabled', true);

        $creator = User::query()->create([
            'name' => 'Network Creator Owner',
            'email' => 'network-creator-' . uniqid() . '@example.com',
            'password' => 'secret',
        ]);
        $orderOwner = User::query()->create([
            'name' => 'Different Order Owner',
            'email' => 'network-order-' . uniqid() . '@example.com',
            'password' => 'secret',
        ]);

        foreach (['network', 'engine'] as $winner) {
            [$affiliate, $link] = OwnerContext::withOwner($creator, function () use ($creator, $winner): array {
                $affiliate = Affiliate::forceCreate([
                    'code' => 'OWN' . uniqid(),
                    'handle' => 'owner-' . mb_strtolower($winner) . '-' . uniqid(),
                    'name' => 'Owner Finalizer Affiliate',
                    'status' => 'active',
                    'commission_type' => 'percentage',
                    'commission_rate' => 1000,
                    'currency' => 'MYR',
                    'owner_type' => $creator->getMorphClass(),
                    'owner_id' => (string) $creator->getKey(),
                ]);
                $site = AffiliateSite::factory()->verified()->forOwner($creator)->create([
                    'domain' => 'owner-finalizer-' . $winner . '.example',
                ]);
                $offer = AffiliateOffer::factory()->published()->autoApprove()->forSite($site)->create();
                manageNetworkOffer($offer, $affiliate);
                $link = app(CreateOfferLink::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey());

                return [$affiliate, $link];
            });

            $order = OwnerContext::withOwner($orderOwner, fn (): Order => Order::factory()->paid()->create([
                'metadata' => [
                    'network_attribution' => decisionNetworkAttributionSnapshot($link, now()->toIso8601String()),
                ],
            ]));

            OwnerContext::withOwner($orderOwner, fn () => app(RecordProvisionalNetworkConversion::class)
                ->handle(new CommissionAttributionRequired($order)));

            $metadata = OwnerContext::withOwner($orderOwner, fn (): array => $order->fresh()->metadata);
            $legId = $metadata['network_attribution']['leg_id'];
            $metadata['engine_touch_at'] = $winner === 'engine' ? $metadata['network_touch_at'] : null;
            $metadata['attribution_winner'] = $winner;
            $metadata['attribution_decision_reason'] = $winner === 'engine' ? 'last_touch' : 'engine_unattributed';
            OwnerContext::withOwner($orderOwner, fn () => $order->update(['metadata' => $metadata]));

            OwnerContext::withOwner($orderOwner, fn () => app(FinalizeNetworkAttribution::class)
                ->handle(new CommissionAttributionRequired($order->fresh())));

            $leg = OwnerContext::withOwner(null, fn (): ?NetworkConversionLeg => NetworkConversionLeg::query()
                ->withoutOwnerScope()
                ->whereKey($legId)
                ->first());

            expect($leg)->toBeInstanceOf(NetworkConversionLeg::class)
                ->and($leg->status)->toBe($winner === 'network' ? LegStatus::Posted : LegStatus::Superseded);
        }
    });

    test('finalizer leaves a leg provisional without an explicit attribution decision', function (): void {
        decisionAttributionRequest('affiliate_network_link', $this->link);

        $order = Order::factory()->paid()->create();
        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        $metadata = $order->fresh()->metadata;
        $metadata['engine_touch_at'] = null;
        $order->update(['metadata' => $metadata]);

        app(FinalizeNetworkAttribution::class)->handle(new CommissionAttributionRequired($order->fresh()));

        $fresh = $order->fresh();

        expect(NetworkConversionLeg::query()->first()->status)->toBe(LegStatus::Provisional)
            ->and($fresh->metadata['attribution_winner'] ?? null)->toBeNull();
    });

    test('finalizer ignores legs that already finalized', function (): void {
        decisionAttributionRequest('affiliate_network_link', $this->link);

        $order = Order::factory()->paid()->create();
        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        $metadata = $order->fresh()->metadata;
        $metadata['engine_touch_at'] = null;
        $metadata['attribution_winner'] = 'network';
        $metadata['attribution_decision_reason'] = 'engine_unattributed';
        $order->update(['metadata' => $metadata]);

        $finalizer = app(FinalizeNetworkAttribution::class);
        $finalizer->handle(new CommissionAttributionRequired($order->fresh()));
        $finalizer->handle(new CommissionAttributionRequired($order->fresh()));

        expect(NetworkConversionLeg::query()->count())->toBe(1)
            ->and(NetworkConversionLeg::query()->first()->status)->toBe(LegStatus::Posted);
    });

    test('a competing finalizer cannot emit a duplicate conversion event', function (): void {
        decisionAttributionRequest('affiliate_network_link', $this->link);

        $order = Order::factory()->paid()->create();
        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

        $metadata = $order->fresh()->metadata;
        $metadata['engine_touch_at'] = null;
        $metadata['attribution_winner'] = 'network';
        $metadata['attribution_decision_reason'] = 'engine_unattributed';
        $order->update(['metadata' => $metadata]);

        config(['affiliate-network.notifications.enabled' => false]);
        $recorded = 0;
        Event::listen(NetworkConversionRecorded::class, function () use (&$recorded): void {
            $recorded++;
        });

        $finalizer = app(FinalizeNetworkAttribution::class);
        $competed = false;
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($finalizer, $order, &$competed): void {
            if (! $competed && str_contains($query->sql, 'local_order_id') && str_contains($query->sql, 'network_conversion_legs')) {
                $competed = true;
                $finalizer->handle(new CommissionAttributionRequired($order->fresh()));
            }
        });

        $finalizer->handle(new CommissionAttributionRequired($order->fresh()));

        expect($competed)->toBeTrue()
            ->and($recorded)->toBe(1)
            ->and(NetworkConversionLeg::query()->sole()->status)->toBe(LegStatus::Posted);
    });

    test('the integrated order pipeline is decorated once', function (): void {
        app()->instance(CartManagerInterface::class, mock(CartManagerInterface::class));

        expect(app(OrderCommissionPipeline::class))->toBeInstanceOf(NetworkOrderCommissionPipeline::class)
            ->and(Event::getRawListeners()[CommissionAttributionRequired::class])->toBe([RunOrderCommissionPipeline::class]);
    });
});
