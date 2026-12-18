<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Exceptions\CommercialEventConflict;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\CreateOfferLink;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\AdjustConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\FinalizeNetworkAttribution;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\RecordProvisionalNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\AffiliateNetwork\Platform\AttributionCookie;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationEvidence;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationQuery;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationReader;
use AIArmada\Affiliates\Features\Conversions\Api\PurchaseHistoryStatus;
use AIArmada\Affiliates\Features\Conversions\Api\RenewalEvidenceRecord;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Models\LinkClick;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** @return array{AffiliateSite, AffiliateOffer, Affiliate, AffiliateOfferLink} */
function parityManagedFixtures(): array
{
    config(['affiliate-network.checkout.enabled' => true]);
    app()->instance(CartManagerInterface::class, mock(CartManagerInterface::class));

    $site = AffiliateSite::factory()->verified()->create();
    $offer = AffiliateOffer::factory()->published()->autoApprove()->forSite($site)->create();
    $affiliate = createTestAffiliate();
    manageNetworkOffer($offer, $affiliate);
    $link = app(CreateOfferLink::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey());

    return [$site, $offer, $affiliate, $link];
}

function parityCommissionRule(string $programId, string $name, string $ruleType, int $priority, array $conditions, int $value): AffiliateCommissionRule
{
    return AffiliateCommissionRule::create([
        'program_id' => $programId,
        'name' => $name,
        'rule_type' => $ruleType,
        'priority' => $priority,
        'conditions' => $conditions,
        'commission_type' => 'percentage',
        'commission_value' => $value,
        'is_active' => true,
    ]);
}

/**
 * @param  list<array<string, mixed>>  $items
 * @param  array<string, mixed>  $orderAttributes
 * @param  array<string, mixed>  $extraMetadata
 */
function parityManagedOrder(AffiliateOfferLink $link, AffiliateSite $site, AffiliateOffer $offer, Affiliate $affiliate, string $number, array $items, array $orderAttributes = [], array $extraMetadata = []): Order
{
    $clickedAt = CarbonImmutable::now()->subSeconds(30);
    $click = LinkClick::create([
        'link_id' => $link->link_id,
        'subject_type' => $link->link->subject_type,
        'subject_id' => $link->canonical_tracking_link_id,
        'occurred_at' => $clickedAt,
        'is_bot' => false,
    ]);

    $subtotal = 0;

    foreach ($items as $item) {
        $subtotal += (int) ($item['unit_price'] ?? 0) * (int) ($item['quantity'] ?? 1);
    }

    $order = Order::factory()->paid()->create(array_merge([
        'order_number' => $number,
        'subtotal' => $subtotal,
        'discount_total' => 0,
        'shipping_total' => 0,
        'tax_total' => 0,
        'grand_total' => $subtotal,
        'currency' => 'MYR',
        'metadata' => array_merge($extraMetadata, ['network_attribution' => AttributionCookie::sign([
            'link_code' => (string) $link->trackedSlug(),
            'affiliate_id' => (string) $affiliate->getKey(),
            'offer_id' => (string) $offer->getKey(),
            'site_id' => (string) $site->getKey(),
            'click_id' => $click->id,
            'clicked_at' => $clickedAt->toIso8601String(),
        ])]),
    ], $orderAttributes));

    foreach ($items as $item) {
        OrderItem::create(array_merge([
            'order_id' => $order->getKey(),
            'name' => 'Parity item',
            'quantity' => 1,
            'unit_price' => 10000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'total' => 10000,
            'currency' => 'MYR',
        ], $item));
    }

    return $order->fresh();
}

function parityFinalizeManaged(Order $order): NetworkConversionLeg
{
    app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

    $metadata = $order->fresh()->metadata;
    $metadata['engine_touch_at'] = null;
    $metadata['attribution_winner'] = 'network';
    $metadata['attribution_decision_reason'] = 'engine_unattributed';
    $order->update(['metadata' => $metadata]);

    app(FinalizeNetworkAttribution::class)->handle(new CommissionAttributionRequired($order->fresh()));

    return NetworkConversionLeg::query()->withoutGlobalScopes()->where('local_order_id', (string) $order->getKey())->firstOrFail();
}

/** @return array{NetworkConversionLeg, Order, Affiliate, AffiliateOffer} */
function parityMixedLineLeg(): array
{
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    $programId = (string) $offer->fresh()->managed_program_id;

    parityCommissionRule($programId, 'Premium sku', 'product', 100, ['sku' => 'PREMIUM-SKU'], 2000);
    parityCommissionRule($programId, 'Standard sku', 'product', 100, ['sku' => 'STANDARD-SKU'], 500);
    config()->set('affiliates.commissions.line_pricing.excluded', ['skus' => ['EXCLUDED-SKU']]);

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-MIXED-001', [
        ['sku' => 'PREMIUM-SKU', 'unit_price' => 10000, 'tax_amount' => 600, 'total' => 10000],
        ['sku' => 'STANDARD-SKU', 'unit_price' => 10000, 'tax_amount' => 600, 'total' => 10000],
        ['sku' => 'EXCLUDED-SKU', 'unit_price' => 10000, 'tax_amount' => 600, 'total' => 10000],
    ], ['discount_total' => 3000, 'shipping_total' => 1000, 'tax_total' => 1800, 'grand_total' => 29800]);

    $leg = parityFinalizeManaged($order);

    return [$leg, $order, $affiliate, $offer];
}

test('managed local order confirmation prices each line with its own rule and excludes ineligible lines', function (): void {
    [$leg] = parityMixedLineLeg();

    expect($leg->status)->toBe(LegStatus::Posted)
        ->and($leg->revenue_minor)->toBe(29800)
        ->and($leg->commission_minor)->toBe(2250)
        ->and($leg->payout_minor)->toBe(2250)
        ->and($leg->metadata['managed_commission_schedule']['mode'] ?? null)->toBe('order_lines')
        ->and(collect($leg->metadata['managed_commission_schedule']['lines'] ?? [])->map(fn (array $line): array => [
            'basis_minor' => $line['basis_minor'],
            'commission_type' => $line['commission_type'],
            'commission_value' => $line['commission_value'],
        ])->all())->toBe([
            ['basis_minor' => 9000, 'commission_type' => 'percentage', 'commission_value' => 2000],
            ['basis_minor' => 9000, 'commission_type' => 'percentage', 'commission_value' => 500],
        ]);
});

test('identical order facts produce the same commission in standalone and managed modes', function (): void {
    [$leg, $order, $affiliate, $offer] = parityMixedLineLeg();

    $lines = $order->items->map(fn (OrderItem $item): array => [
        'key' => (string) $item->getKey(),
        'sku' => $item->sku,
        'purchasable_type' => $item->purchasable_type,
        'purchasable_id' => $item->purchasable_id !== null ? (string) $item->purchasable_id : null,
        'category' => is_array($item->metadata) ? ($item->metadata['category'] ?? null) : null,
        'quantity' => (int) $item->quantity,
        'unit_price_minor' => (int) $item->unit_price,
        'discount_minor' => (int) $item->discount_amount,
        'tax_minor' => (int) $item->tax_amount,
    ])->all();

    $standalone = app(CartConversionRecording::class)->recordForOrderPayload([
        'idempotency_key' => 'parity-standalone-001',
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_program_id' => (string) $offer->fresh()->managed_program_id,
        'subject_key' => 'order:' . $order->getKey(),
        'subject_instance' => 'order',
        'external_reference' => 'PARITY-MIXED-001-STANDALONE',
        'conversion_type' => 'purchase',
        'subtotal' => 30000,
        'total' => 29800,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::instance($order->paid_at),
        'lines' => $lines,
        'order_discount_minor' => 3000,
        'order_shipping_minor' => 1000,
        'conversion_classification' => new ConversionClassificationEvidence('orders', PurchaseHistoryStatus::Unknown, evidenceReference: 'order:' . $order->getKey()),
    ]);

    expect($standalone?->commissionMinor)->toBe(2250)
        ->and($leg->commission_minor)->toBe($standalone?->commissionMinor);
});

test('managed confirmation applies first purchase classification from authoritative order history', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    parityCommissionRule((string) $offer->fresh()->managed_program_id, 'First purchase', 'first_purchase', 10, [], 3000);
    $customerId = (string) Str::uuid();

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-FIRST-001', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ], ['customer_type' => User::class, 'customer_id' => $customerId]);

    $leg = parityFinalizeManaged($order);

    expect($leg->commission_minor)->toBe(3000)
        ->and($leg->metadata['managed_pricing_context']['is_first_purchase'] ?? null)->toBeTrue()
        ->and($leg->metadata['managed_pricing_context']['purchase_classification'] ?? null)->toBe('first');
});

test('managed confirmation applies repeat classification when a prior qualifying order exists', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    parityCommissionRule((string) $offer->fresh()->managed_program_id, 'First purchase', 'first_purchase', 10, [], 3000);
    $customerId = (string) Str::uuid();

    Order::factory()->paid()->create([
        'customer_type' => User::class,
        'customer_id' => $customerId,
        'paid_at' => CarbonImmutable::now()->subDay(),
    ]);

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-REPEAT-001', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ], ['customer_type' => User::class, 'customer_id' => $customerId]);

    $leg = parityFinalizeManaged($order);

    expect($leg->commission_minor)->toBe(1000)
        ->and($leg->metadata['managed_pricing_context']['is_repeat_purchase'] ?? null)->toBeTrue()
        ->and($leg->metadata['managed_pricing_context']['purchase_classification'] ?? null)->toBe('repeat');
});

test('managed confirmation applies verified renewal classification from the classification reader', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    parityCommissionRule((string) $offer->fresh()->managed_program_id, 'Renewal', 'product', 90, ['is_renewal' => true], 4000);
    $customerId = (string) Str::uuid();

    app()->instance(ConversionClassificationReader::class, new class implements ConversionClassificationReader
    {
        public function resolve(ConversionClassificationQuery $query): ?ConversionClassificationEvidence
        {
            if ($query->eventReference !== 'PARITY-RENEWAL-001') {
                return null;
            }

            return new ConversionClassificationEvidence(
                'subscriptions',
                PurchaseHistoryStatus::Repeat,
                new RenewalEvidenceRecord('ORIGINAL-REF', 'sub-123', 'renewal:1'),
                'history:renewal',
            );
        }
    });

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-RENEWAL-001', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ], [
        'customer_type' => User::class,
        'customer_id' => $customerId,
    ], [
        'renewal_of' => 'ORIGINAL-REF',
        'subscription_reference' => 'sub-123',
        'affiliate_conversion_type' => 'renewal',
    ]);

    $leg = parityFinalizeManaged($order);

    expect($leg->commission_minor)->toBe(4000)
        ->and($leg->metadata['managed_pricing_context']['is_renewal'] ?? null)->toBeTrue()
        ->and($leg->metadata['managed_pricing_context']['purchase_classification'] ?? null)->toBe('renewal')
        ->and($leg->metadata['managed_pricing_context']['renewal_of'] ?? null)->toBe('ORIGINAL-REF');
});

test('provisional replay and finalization replay do not change the managed line commission', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    parityCommissionRule((string) $offer->fresh()->managed_program_id, 'Premium sku', 'product', 100, ['sku' => 'PREMIUM-SKU'], 2000);

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-REPLAY-001', [
        ['sku' => 'PREMIUM-SKU', 'unit_price' => 10000, 'total' => 10000],
    ]);

    $listener = app(RecordProvisionalNetworkConversion::class);
    $listener->handle(new CommissionAttributionRequired($order));
    $listener->handle(new CommissionAttributionRequired($order->fresh()));

    $provisional = NetworkConversionLeg::query()->sole();
    expect($provisional->status)->toBe(LegStatus::Provisional)
        ->and($provisional->commission_minor)->toBe(2000);

    $metadata = $order->fresh()->metadata;
    $metadata['engine_touch_at'] = null;
    $metadata['attribution_winner'] = 'network';
    $metadata['attribution_decision_reason'] = 'engine_unattributed';
    $order->update(['metadata' => $metadata]);

    $finalizer = app(FinalizeNetworkAttribution::class);
    $finalizer->handle(new CommissionAttributionRequired($order->fresh()));
    $finalizer->handle(new CommissionAttributionRequired($order->fresh()));

    expect(NetworkConversionLeg::query()->count())->toBe(1)
        ->and($provisional->fresh()->commission_minor)->toBe(2000);
});

test('managed mixed-rate line commission fails closed on partial refunds and zeroes on full refund', function (): void {
    [$leg] = parityMixedLineLeg();
    $adjust = app(AdjustConversionLeg::class);

    expect(fn () => $adjust->execute((string) $leg->getKey(), 'PARITY-REFUND-HALF', null, 'partial refund', 14900))
        ->toThrow(InvalidArgumentException::class)
        ->and(NetworkConversionLeg::query()->where('parent_leg_id', $leg->getKey())->count())->toBe(0);

    $full = $adjust->execute((string) $leg->getKey(), 'PARITY-REFUND-FULL', null, 'full refund', 0);

    expect($full->revenue_minor)->toBe(-29800)
        ->and($full->commission_minor)->toBe(-2250)
        ->and((int) $leg->fresh()->commission_minor + (int) $full->commission_minor)->toBe(0);
});

test('managed homogeneous line commission reprices proportionally on partial refunds idempotently', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    parityCommissionRule((string) $offer->fresh()->managed_program_id, 'Premium sku', 'product', 100, ['sku' => 'PREMIUM-SKU'], 2000);

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-HOMOGENEOUS-001', [
        ['sku' => 'PREMIUM-SKU', 'unit_price' => 10000, 'total' => 10000],
        ['sku' => 'PREMIUM-SKU', 'unit_price' => 10000, 'total' => 10000],
    ]);

    $leg = parityFinalizeManaged($order);
    $adjust = app(AdjustConversionLeg::class);

    expect($leg->commission_minor)->toBe(4000);

    $partial = $adjust->execute((string) $leg->getKey(), 'PARITY-HOMOGENEOUS-HALF', null, 'partial refund', 10000);

    expect($partial->revenue_minor)->toBe(-10000)
        ->and($partial->commission_minor)->toBe(-2000);

    $replay = $adjust->execute((string) $leg->getKey(), 'PARITY-HOMOGENEOUS-HALF', null, 'partial refund', 10000);

    expect((string) $replay->getKey())->toBe((string) $partial->getKey())
        ->and(NetworkConversionLeg::query()->where('parent_leg_id', $leg->getKey())->count())->toBe(1);
});

test('managed provisional quote does not consume promotions and confirmation consumes exactly once', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();

    $promotion = AffiliateCommissionPromotion::create([
        'program_id' => (string) $offer->fresh()->managed_program_id,
        'name' => 'Parity single-use bonus',
        'bonus_type' => 'flat',
        'bonus_value' => 200,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDay(),
        'max_uses' => 1,
        'current_uses' => 0,
    ]);

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-PROMO-001', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ]);

    app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));

    $provisional = NetworkConversionLeg::query()->sole();

    expect($provisional->commission_minor)->toBe(1200)
        ->and($promotion->fresh()->current_uses)->toBe(0);

    $metadata = $order->fresh()->metadata;
    $metadata['engine_touch_at'] = null;
    $metadata['attribution_winner'] = 'network';
    $metadata['attribution_decision_reason'] = 'engine_unattributed';
    $order->update(['metadata' => $metadata]);

    $finalizer = app(FinalizeNetworkAttribution::class);
    $finalizer->handle(new CommissionAttributionRequired($order->fresh()));
    $finalizer->handle(new CommissionAttributionRequired($order->fresh()));

    expect($provisional->fresh()->commission_minor)->toBe(1200)
        ->and($promotion->fresh()->current_uses)->toBe(1);
});

test('managed confirmation rejects order lines changed after the provisional quote', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-MUTATED-001', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ]);

    app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));
    $leg = NetworkConversionLeg::query()->sole();

    $order->items->firstOrFail()->forceFill(['unit_price' => 20000])->save();

    $metadata = $order->fresh()->metadata;
    $metadata['engine_touch_at'] = null;
    $metadata['attribution_winner'] = 'network';
    $metadata['attribution_decision_reason'] = 'engine_unattributed';
    $order->update(['metadata' => $metadata]);

    expect(fn () => app(FinalizeNetworkAttribution::class)->handle(new CommissionAttributionRequired($order->fresh())))
        ->toThrow(CommercialEventConflict::class)
        ->and($leg->fresh()->status)->toBe(LegStatus::Provisional);
});

test('managed order without lines prices on the subtotal basis instead of the grand total', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-NOLINES-001', [], [
        'subtotal' => 10000,
        'discount_total' => 0,
        'shipping_total' => 1000,
        'tax_total' => 20000,
        'grand_total' => 31000,
    ]);

    $leg = parityFinalizeManaged($order);

    expect($leg->commission_minor)->toBe(1000)
        ->and($leg->metadata['managed_commission_schedule']['original_basis_minor'] ?? null)->toBe(10000)
        ->and($leg->metadata['managed_commission_schedule']['original_revenue_minor'] ?? null)->toBe(31000);
});

test('managed order with only excluded lines earns no commission', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    config()->set('affiliates.commissions.line_pricing.excluded', ['skus' => ['EXCLUDED-SKU']]);

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-EXCLUDED-001', [
        ['sku' => 'EXCLUDED-SKU', 'unit_price' => 10000, 'total' => 10000],
    ]);

    $leg = parityFinalizeManaged($order);

    expect($leg->commission_minor)->toBe(0)
        ->and($leg->metadata['managed_commission_schedule']['lines'] ?? null)->toBe([]);
});

test('managed adjustment rejects a same-revenue correction without creating a companion leg', function (): void {
    [$leg] = parityMixedLineLeg();

    expect(fn () => app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'PARITY-SAME-REVENUE', null, 'same revenue', 29800))
        ->toThrow(InvalidArgumentException::class)
        ->and(NetworkConversionLeg::query()->where('parent_leg_id', $leg->getKey())->count())->toBe(0);
});

test('managed adjustment rejects tampered accepted line terms without creating a companion leg', function (): void {
    [$leg] = parityMixedLineLeg();
    $schedule = $leg->metadata['managed_commission_schedule'];
    unset($schedule['original_revenue_minor']);
    $leg->forceFill(['metadata' => array_merge($leg->metadata, ['managed_commission_schedule' => $schedule])])->save();

    expect(fn () => app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'PARITY-TAMPERED-TERMS', null, 'partial refund', 14900))
        ->toThrow(InvalidArgumentException::class)
        ->and(NetworkConversionLeg::query()->where('parent_leg_id', $leg->getKey())->count())->toBe(0);
});

test('managed line commission reprices large monetary inputs exactly', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-LARGE-001', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 3000000000, 'total' => 3000000000],
    ]);

    $leg = parityFinalizeManaged($order);

    expect($leg->commission_minor)->toBe(300000000);

    $partial = app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'PARITY-LARGE-REFUND', null, 'partial refund', 2000000000);

    expect($partial->revenue_minor)->toBe(-1000000000)
        ->and($partial->commission_minor)->toBe(-100000000);
});

test('managed aggregate pricing with facts applies offer subject context', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    $offer->forceFill(['subject_type' => 'product', 'subject_key' => 'OFFER-PROD-1'])->save();
    parityCommissionRule((string) $offer->fresh()->managed_program_id, 'Offer product', 'product', 100, ['product_id' => 'OFFER-PROD-1'], 2000);

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-AGGREGATE-SUBJECT-001', [], [
        'subtotal' => 10000,
        'shipping_total' => 1000,
        'grand_total' => 11000,
    ]);

    $leg = parityFinalizeManaged($order);

    expect($leg->commission_minor)->toBe(2000);
});

test('managed line pricing maps line product and category vocabulary without leaking offer subject', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    $programId = (string) $offer->fresh()->managed_program_id;
    $offer->forceFill(['subject_type' => 'product', 'subject_key' => '11111111-1111-4111-8111-111111111111'])->save();
    parityCommissionRule($programId, 'Shared product', 'product', 100, ['product_id' => '11111111-1111-4111-8111-111111111111'], 2000);
    parityCommissionRule($programId, 'Shoes category', 'category', 90, ['category_id' => 'shoes'], 5000);

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-LINE-VOCAB-001', [
        ['sku' => 'A-SKU', 'unit_price' => 10000, 'total' => 10000, 'purchasable_type' => 'product', 'purchasable_id' => '11111111-1111-4111-8111-111111111111'],
        ['sku' => 'B-SKU', 'unit_price' => 10000, 'total' => 10000, 'purchasable_type' => 'product', 'purchasable_id' => '22222222-2222-4222-8222-222222222222', 'metadata' => ['category' => 'shoes']],
        ['sku' => 'C-SKU', 'unit_price' => 10000, 'total' => 10000, 'purchasable_type' => 'product', 'purchasable_id' => '33333333-3333-4333-8333-333333333333'],
    ]);

    $leg = parityFinalizeManaged($order);

    expect($leg->commission_minor)->toBe(8000);
});

test('managed repeat affiliate conversion history counts prior managed conversions', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    parityCommissionRule((string) $offer->fresh()->managed_program_id, 'Repeat affiliate conversion', 'product', 100, ['is_repeat_affiliate_conversion' => true], 3000);
    $customerId = (string) Str::uuid();

    $first = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-REPEAT-HISTORY-001', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ], ['customer_type' => User::class, 'customer_id' => $customerId]);
    $firstLeg = parityFinalizeManaged($first);

    expect($firstLeg->commission_minor)->toBe(1000)
        ->and($firstLeg->metadata['managed_pricing_context']['is_repeat_affiliate_conversion'] ?? null)->toBeFalse();

    $second = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-REPEAT-HISTORY-002', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ], ['customer_type' => User::class, 'customer_id' => $customerId]);
    $secondLeg = parityFinalizeManaged($second);

    expect($secondLeg->commission_minor)->toBe(3000)
        ->and($secondLeg->metadata['managed_pricing_context']['is_repeat_affiliate_conversion'] ?? null)->toBeTrue();
});

test('managed confirmation honors explicit conversion type without renewal claims', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    parityCommissionRule((string) $offer->fresh()->managed_program_id, 'Renewal', 'product', 90, ['is_renewal' => true], 4000);
    $customerId = (string) Str::uuid();

    app()->instance(ConversionClassificationReader::class, new class implements ConversionClassificationReader
    {
        public function resolve(ConversionClassificationQuery $query): ?ConversionClassificationEvidence
        {
            if ($query->eventReference !== 'PARITY-EXPLICIT-RENEWAL-001') {
                return null;
            }

            return new ConversionClassificationEvidence(
                'subscriptions',
                PurchaseHistoryStatus::Repeat,
                new RenewalEvidenceRecord('ORIGINAL-REF', 'sub-123', 'renewal:1'),
                'history:renewal',
            );
        }
    });

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-EXPLICIT-RENEWAL-001', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ], [
        'customer_type' => User::class,
        'customer_id' => $customerId,
    ], [
        'affiliate_conversion_type' => 'renewal',
    ]);

    $leg = parityFinalizeManaged($order);

    expect($leg->commission_minor)->toBe(4000)
        ->and($leg->metadata['managed_pricing_context']['is_renewal'] ?? null)->toBeTrue();
});

test('managed line discount apportionment is deterministic by item key', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    $programId = (string) $offer->fresh()->managed_program_id;
    parityCommissionRule($programId, 'A sku', 'product', 100, ['sku' => 'A-SKU'], 10000);
    parityCommissionRule($programId, 'B sku', 'product', 100, ['sku' => 'B-SKU'], 0);

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-ORDER-001', [
        ['sku' => 'A-SKU', 'unit_price' => 100, 'total' => 100],
        ['sku' => 'B-SKU', 'unit_price' => 100, 'total' => 100],
    ], ['discount_total' => 5, 'grand_total' => 195]);

    $order->items->firstWhere('sku', 'A-SKU')->forceFill(['id' => 'ffffffff-ffff-4fff-8fff-ffffffffffff'])->save();
    $order->items->firstWhere('sku', 'B-SKU')->forceFill(['id' => '00000000-0000-4000-8000-000000000001'])->save();

    $leg = parityFinalizeManaged($order->fresh());

    expect($leg->commission_minor)->toBe(98);
});

test('managed leg schedule records the resolved policy provenance', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    $programId = (string) $offer->fresh()->managed_program_id;
    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft($programId, ['commission_type' => 'percentage', 'commission_value' => 1000]);
    $admin->activate($versionId, CarbonImmutable::now()->subDay());

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-POLICY-001', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ]);

    $leg = parityFinalizeManaged($order);

    expect($leg->commission_minor)->toBe(1000)
        ->and($leg->metadata['managed_commission_schedule']['policy_version_id'] ?? null)->toBe($versionId);
});

test('managed repeat history does not count prior conversions of another affiliate owner', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    $programId = (string) $offer->fresh()->managed_program_id;
    parityCommissionRule($programId, 'Repeat affiliate conversion', 'product', 100, ['is_repeat_affiliate_conversion' => true], 3000);
    $customerId = (string) Str::uuid();

    $otherOwner = User::factory()->create();
    $otherAffiliate = OwnerContext::withOwner($otherOwner, fn (): Affiliate => Affiliate::forceCreate([
        'code' => 'OTHER' . uniqid(),
        'handle' => 'other-' . uniqid(),
        'name' => 'Other owner affiliate',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
        'owner_type' => $otherOwner->getMorphClass(),
        'owner_id' => (string) $otherOwner->getKey(),
    ]));
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $otherAffiliate->getKey(),
        'program_id' => $programId,
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subMinutes(2),
        'approved_at' => CarbonImmutable::now()->subMinute(),
    ]);
    $otherLink = app(CreateOfferLink::class)->execute((string) $offer->getKey(), (string) $otherAffiliate->getKey());

    $first = parityManagedOrder($otherLink, $site, $offer, $otherAffiliate, 'PARITY-REPEAT-OWNER-001', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ], ['customer_type' => User::class, 'customer_id' => $customerId]);
    $firstLeg = parityFinalizeManaged($first);

    $second = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-REPEAT-OWNER-002', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ], ['customer_type' => User::class, 'customer_id' => $customerId]);
    $secondLeg = parityFinalizeManaged($second);

    expect($firstLeg->commission_minor)->toBe(1000)
        ->and($secondLeg->commission_minor)->toBe(1000)
        ->and($secondLeg->metadata['managed_pricing_context']['is_repeat_affiliate_conversion'] ?? null)->toBeFalse();

    $third = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-REPEAT-OWNER-003', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ], ['customer_type' => User::class, 'customer_id' => $customerId]);
    $thirdLeg = parityFinalizeManaged($third);

    expect($thirdLeg->commission_minor)->toBe(3000)
        ->and($thirdLeg->metadata['managed_pricing_context']['is_repeat_affiliate_conversion'] ?? null)->toBeTrue();
});

test('managed repeat history ignores prior non-purchase events', function (): void {
    [$site, $offer, $affiliate, $link] = parityManagedFixtures();
    $programId = (string) $offer->fresh()->managed_program_id;
    parityCommissionRule($programId, 'Repeat affiliate conversion', 'product', 100, ['is_repeat_affiliate_conversion' => true], 3000);
    $customerId = (string) Str::uuid();

    $priorOrder = Order::factory()->paid()->create([
        'customer_type' => User::class,
        'customer_id' => $customerId,
        'currency' => 'MYR',
        'paid_at' => CarbonImmutable::now()->subHour(),
    ]);
    NetworkConversionLeg::factory()->forOffer($offer)->create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'managed_program_id' => $programId,
        'local_order_id' => (string) $priorOrder->getKey(),
        'event_type' => 'lead',
        'status' => LegStatus::Posted,
        'occurred_at' => CarbonImmutable::now()->subHour(),
        'commission_currency' => 'MYR',
    ]);

    $order = parityManagedOrder($link, $site, $offer, $affiliate, 'PARITY-REPEAT-NONPURCHASE-001', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ], ['customer_type' => User::class, 'customer_id' => $customerId]);
    $leg = parityFinalizeManaged($order);

    expect($leg->commission_minor)->toBe(1000)
        ->and($leg->metadata['managed_pricing_context']['is_repeat_affiliate_conversion'] ?? null)->toBeFalse();
});
