<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\FinancialRevenueRateProvider;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Conversions\Actions\RecordAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Fraud\Api\FraudApi;
use AIArmada\Affiliates\Features\Fraud\Api\FraudAssessment;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Processing as OrderProcessing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

it('records affiliate conversions when order commission attribution is required', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'ORDER-AFF',
        'name' => 'Order Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 100,
        'currency' => 'MYR',
    ]);

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart);
    $cart->add('order-item-1', 'Order item', 10.00, 1);

    $cartId = $cart->getId();
    $orderReference = 'ORD-LISTENER-001';

    expect($cartId)->not()->toBeNull();

    $order = Order::factory()->paid()->create([
        'order_number' => $orderReference,
        'metadata' => [
            'cart_id' => $cartId,
        ],
    ]);

    event(new CommissionAttributionRequired($order));

    $conversion = AffiliateConversion::query()->sole();

    expect($conversion->external_reference)->toBe($orderReference)
        ->and($conversion->conversion_type)->toBe('purchase');
});

it('fails closed when an order carries a malformed owner tuple', function (): void {
    Log::spy();

    $affiliate = Affiliate::create([
        'code' => 'ORDER-AFF-MALFORMED',
        'name' => 'Order Affiliate Malformed',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 100,
        'currency' => 'MYR',
    ]);

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart);
    $cart->add('order-item-2', 'Order item', 10.00, 1);

    $cartId = $cart->getId();

    expect($cartId)->not()->toBeNull();

    $order = Order::factory()->paid()->create([
        'order_number' => 'ORD-LISTENER-MALFORMED-001',
        'metadata' => [
            'cart_id' => $cartId,
        ],
    ]);

    $bogusType = 'Nonexistent\\OwnerModel\\ThatDoesNotExist';
    $bogusId = Str::uuid()->toString();
    DB::table($order->getTable())->where('id', $order->id)->update([
        'owner_type' => $bogusType,
        'owner_id' => $bogusId,
    ]);
    $order = $order->fresh();

    event(new CommissionAttributionRequired($order));

    expect(AffiliateConversion::query()->count())->toBe(0);

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('orders.commission_attribution_skipped_malformed_owner_tuple', Mockery::on(function (array $context) use ($order, $bogusType): bool {
            return ($context['order_id'] ?? null) === $order->id
                && ($context['owner_type'] ?? null) === $bogusType
                && array_key_exists('message', $context);
        }));
});

it('leaves registration-line commissions to the checkout registration step', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'ORDER-AFF-REGISTRATIONS',
        'name' => 'Registration Line Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 100,
        'currency' => 'MYR',
    ]);

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart);
    $cart->add('registration-line-item', 'Ticket registration', 10.00, 1);

    $order = Order::factory()->paid()->create([
        'order_number' => 'ORD-REGISTRATION-LINES-001',
        'metadata' => [
            'cart_id' => $cart->getId(),
            'payment_data' => [
                'affiliate_commission' => ['strategy' => 'registration_lines'],
            ],
        ],
    ]);

    event(new CommissionAttributionRequired($order));

    expect(AffiliateConversion::query()->count())->toBe(0);
});

it('uses the explicit checkout idempotency key for frozen commercial conversions', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'ORDER-AFF-FROZEN',
        'name' => 'Frozen Attribution Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);

    $program = AffiliateProgram::create([
        'name' => 'Frozen attribution program',
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'MYR',
    ]);
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(2),
        'approved_at' => CarbonImmutable::now()->subDay(),
    ]);
    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart, [
        'affiliate_program_id' => $program->id,
    ]);
    $cart->add('frozen-item', 'Ticket registration', 100.00, 1);
    $attribution = AffiliateAttribution::query()
        ->where('affiliate_id', $affiliate->getKey())
        ->where('cart_identifier', $cart->getIdentifier())
        ->firstOrFail();

    $action = app(RecordAffiliateConversion::class);
    $payload = [
        'idempotency_key' => 'stable-ticket-registration-key',
        'external_reference' => 'ticket:order-id:registration-id',
        'conversion_type' => 'purchase',
        'subtotal' => 10_000,
        'total' => 10_000,
        'commission_currency' => 'MYR',
    ];
    $first = $action->recordFrozen($cart, (string) $attribution->getKey(), $payload);
    $retry = $action->recordFrozen($cart, (string) $attribution->getKey(), $payload);

    $storedIdempotencyKey = hash('sha256', implode('|', [
        'affiliate-conversion',
        $attribution->owner_type ?? 'global',
        $attribution->owner_id ?? 'global',
        (string) $affiliate->getKey(),
        'stable-ticket-registration-key',
    ]));

    expect($first?->id)->toBe($retry?->id)
        ->and(AffiliateConversion::query()->count())->toBe(1)
        ->and(AffiliateConversion::query()->sole()->idempotency_key)->toBe($storedIdempotencyKey)
        ->and(AffiliateConversion::query()->sole()->metadata['caller_idempotency_key'])->toBe('stable-ticket-registration-key')
        ->and(fn () => $action->recordFrozen($cart, (string) $attribution->getKey(), array_replace($payload, ['total' => 20_000])))
        ->toThrow(InvalidArgumentException::class, 'different recorded terms');
});

it('namespaces explicit idempotency keys by affiliate', function (): void {
    $firstAffiliate = Affiliate::create([
        'code' => 'ORDER-AFF-KEY-A',
        'name' => 'Idempotency Affiliate A',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $secondAffiliate = Affiliate::create([
        'code' => 'ORDER-AFF-KEY-B',
        'name' => 'Idempotency Affiliate B',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $firstAffiliate->getKey(), $cart);
    $cart->add('same-key-item-a', 'Same key item', 100.00, 1);
    $firstAttribution = AffiliateAttribution::query()
        ->where('affiliate_id', $firstAffiliate->getKey())
        ->where('cart_identifier', $cart->getIdentifier())
        ->firstOrFail();

    $secondAttribution = $firstAttribution->replicate();
    $secondAttribution->affiliate_id = $secondAffiliate->getKey();
    $secondAttribution->affiliate_code = $secondAffiliate->code;
    $secondAttribution->save();

    $action = app(RecordAffiliateConversion::class);
    $common = [
        'idempotency_key' => 'same-caller-key',
        'subtotal' => 10_000,
        'total' => 10_000,
        'commission_currency' => 'MYR',
    ];

    $first = $action->recordFrozen($cart, (string) $firstAttribution->getKey(), [
        ...$common,
        'external_reference' => 'ticket:first-affiliate',
    ]);
    $second = $action->recordFrozen($cart, (string) $secondAttribution->getKey(), [
        ...$common,
        'external_reference' => 'ticket:second-affiliate',
    ]);

    expect($first?->id)->not->toBe($second?->id)
        ->and(AffiliateConversion::query()->count())->toBe(2)
        ->and(AffiliateConversion::query()->pluck('idempotency_key')->unique())->toHaveCount(2);
});

it('rejects payload attribution overrides that disagree with the frozen row', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'ORDER-AFF-OVERRIDE',
        'name' => 'Frozen Attribution Override Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);

    $program = AffiliateProgram::create([
        'name' => 'Frozen override program',
        'status' => ProgramStatus::Active,
        'visibility' => 'public',
        'requires_approval' => false,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'MYR',
    ]);
    $link = AffiliateLink::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'destination_url' => 'https://example.com/product',
        'tracking_url' => 'https://example.com/go/frozen-override',
    ]);

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart, [
        'affiliate_program_id' => (string) $program->getKey(),
        'affiliate_link_id' => (string) $link->getKey(),
    ]);
    $cart->add('frozen-override-item', 'Ticket registration', 100.00, 1);
    $attribution = AffiliateAttribution::query()
        ->where('affiliate_id', $affiliate->getKey())
        ->where('cart_identifier', $cart->getIdentifier())
        ->firstOrFail();

    foreach ([
        'affiliate_code' => 'SOMEONE-ELSE',
        'affiliate_link_id' => (string) Str::uuid(),
        'affiliate_program_id' => (string) Str::uuid(),
    ] as $key => $value) {
        expect(fn () => app(RecordAffiliateConversion::class)->recordFrozen($cart, (string) $attribution->getKey(), [
            'external_reference' => 'ticket:frozen-override:' . $key,
            $key => $value,
            'subtotal' => 10_000,
            'total' => 10_000,
            'commission_currency' => 'MYR',
        ]))->toThrow(InvalidArgumentException::class, 'Frozen commission attribution');
    }

    expect(AffiliateConversion::query()->count())->toBe(0);
});

it('rejects frozen commercial conversion recording for a Dawah-purpose affiliate', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'ORDER-AFF-DAWAH',
        'name' => 'Dawah Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
        'purpose' => 'share_member',
    ]);

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart);
    $cart->add('dawah-ticket-item', 'Ticket registration', 100.00, 1);
    $attribution = AffiliateAttribution::query()
        ->where('affiliate_id', $affiliate->getKey())
        ->where('cart_identifier', $cart->getIdentifier())
        ->firstOrFail();

    expect(fn () => app(RecordAffiliateConversion::class)->recordFrozen(
        $cart,
        (string) $attribution->getKey(),
        ['external_reference' => 'dawah-ticket-registration'],
    ))->toThrow(InvalidArgumentException::class, 'commercial-purpose');

    expect(AffiliateConversion::query()->count())->toBe(0);
});

it('records zero-value conversions for free orders without phantom money', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'ORDER-AFF-FREE',
        'name' => 'Order Affiliate Free',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 100,
        'currency' => 'MYR',
    ]);

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart);
    $cart->add('free-item-1', 'Free item', 0.00, 1);

    $cartId = $cart->getId();

    expect($cartId)->not()->toBeNull();

    $order = Order::factory()->create([
        'order_number' => 'ORD-LISTENER-FREE-001',
        'status' => OrderProcessing::class,
        'paid_at' => now(),
        'subtotal' => 0,
        'discount_total' => 0,
        'shipping_total' => 0,
        'tax_total' => 0,
        'grand_total' => 0,
        'currency' => 'MYR',
        'metadata' => [
            'cart_id' => $cartId,
        ],
    ]);

    event(new CommissionAttributionRequired($order));

    $conversion = AffiliateConversion::query()->sole();
    $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'MYR')->first()->fresh();

    expect($conversion->commission_minor)->toBe(0)
        ->and($balance->holding_minor)->toBe(0)
        ->and($balance->available_minor)->toBe(0)
        ->and($balance->lifetime_earnings_minor)->toBe(0);
});

it('does not consume a promotion twice when a conversion is replayed', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'PROMO-RETRY',
        'name' => 'Promotion retry',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $program = AffiliateProgram::create([
        'name' => 'Retry program',
        'slug' => 'promotion-retry',
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'cookie_lifetime_days' => 30,
    ]);
    $promotion = AffiliateCommissionPromotion::create([
        'program_id' => $program->id,
        'name' => 'Limited bonus',
        'bonus_type' => 'flat',
        'bonus_value' => 500,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDay(),
        'max_uses' => 3,
    ]);
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(2),
        'approved_at' => CarbonImmutable::now()->subDay(),
    ]);
    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart, [
        'affiliate_program_id' => (string) $program->getKey(),
    ]);
    $cart->add('promo-retry-item', 'Order item', 10.00, 1);
    $payload = [
        'affiliate_id' => $affiliate->id,
        'affiliate_program_id' => $program->id,
        'external_reference' => 'PROMOTION-RETRY-ORDER',
        'subtotal' => 10000,
        'total' => 10000,
    ];

    $record = app(RecordAffiliateConversion::class);
    $first = $record->record($cart, $payload);
    $second = $record->record($cart, $payload);

    expect($first)->not->toBeNull()
        ->and($second->id)->toBe($first->id)
        ->and($promotion->fresh()->current_uses)->toBe(1)
        ->and(AffiliateConversion::query()->where('external_reference', 'PROMOTION-RETRY-ORDER')->count())->toBe(1);
});

it('does not duplicate a cart conversion after its commission rate changes', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'REPRICE-RETRY',
        'name' => 'Reprice retry',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart);
    $cart->add('reprice-item', 'Order item', 10.00, 1);
    $payload = ['affiliate_id' => $affiliate->id, 'subtotal' => 10000, 'total' => 10000];
    $record = app(RecordAffiliateConversion::class);
    $first = $record->record($cart, $payload);

    $affiliate->update(['commission_rate' => 2000]);
    $second = $record->record($cart, $payload);

    expect($first)->not->toBeNull()
        ->and($second->id)->toBe($first->id)
        ->and(AffiliateConversion::query()->where('affiliate_id', $affiliate->id)->count())->toBe(1);
});

it('freezes the commission decision when the raw attribution event is replayed with a different cart', function (): void {
    $first = createTestAffiliate();
    $second = createTestAffiliate();
    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $first->getKey(), $cart);
    $cart->add('commission-replay-item', 'Order item', 100.00, 1);
    $order = Order::factory()->paid()->create(['metadata' => ['cart_id' => $cart->getId()]]);

    event(new CommissionAttributionRequired($order));

    $completedAt = $order->fresh()->commission_attributed_at;
    app(CartAttribution::class)->attach((string) $second->getKey(), $cart);
    event(new CommissionAttributionRequired($order));

    expect($completedAt)->not->toBeNull()
        ->and($order->fresh()->commission_attributed_at->equalTo($completedAt))->toBeTrue()
        ->and(AffiliateConversion::query()->count())->toBe(1)
        ->and(AffiliateConversion::query()->sole()->affiliate_id)->toBe($first->id);
});

it('rolls back a cancelled conversion write without marking attribution complete', function (): void {
    $affiliate = createTestAffiliate();
    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart);
    $cart->add('cancelled-conversion-item', 'Order item', 100.00, 1);
    $order = Order::factory()->paid()->create(['metadata' => ['cart_id' => $cart->getId()]]);
    $veto = true;
    AffiliateConversion::creating(static function () use (&$veto): bool {
        return ! $veto;
    });

    expect(fn () => event(new CommissionAttributionRequired($order)))
        ->toThrow(LogicException::class, 'Affiliate conversion creation was cancelled.');

    expect($order->fresh()->commission_attributed_at)->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(0)
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->id)->sum('lifetime_earnings_minor'))->toBe(0);

    $veto = false;
    event(new CommissionAttributionRequired($order));
    event(new CommissionAttributionRequired($order));

    expect($order->fresh()->commission_attributed_at)->not->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(1);
});

it('rolls back conversion recording when fraud rejection cannot be persisted', function (): void {
    $affiliate = createTestAffiliate();
    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart);
    $cart->add('fraud-veto-item', 'Order item', 100.00, 1);

    $fraud = Mockery::mock(FraudApi::class);
    $fraud->shouldReceive('analyzeConversion')->once()->andReturn(new FraudAssessment(false, 100, []));
    app()->instance(FraudApi::class, $fraud);
    AffiliateConversion::updating(static fn (): bool => false);

    expect(fn () => app(RecordAffiliateConversion::class)->record($cart, [
        'external_reference' => 'fraud-veto-order',
        'subtotal' => 10000,
        'total' => 10000,
    ]))->toThrow(LogicException::class, 'Affiliate conversion fraud rejection was cancelled.');

    expect(AffiliateConversion::query()->count())->toBe(0)
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->id)->sum('lifetime_earnings_minor'))->toBe(0);
});

it('does not attribute an unpaid order even when a raw attribution event is dispatched', function (): void {
    $affiliate = createTestAffiliate();
    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart);
    $cart->add('unpaid-attribution-item', 'Order item', 100.00, 1);
    $order = Order::factory()->create(['metadata' => ['cart_id' => $cart->getId()]]);

    event(new CommissionAttributionRequired($order));

    expect($order->fresh()->commission_attributed_at)->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(0);

    $order->forceFill(['status' => OrderProcessing::class, 'paid_at' => now()])->save();
    event(new CommissionAttributionRequired($order));
    event(new CommissionAttributionRequired($order));

    expect($order->fresh()->commission_attributed_at)->not->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(1);
});

it('defers mixed-currency commission posting atomically and replays accepted obligations without repricing', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'FX-POSTING',
        'name' => 'Financial posting affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
    $program = AffiliateProgram::create([
        'name' => 'Financial posting program',
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'USD',
    ]);
    $at = CarbonImmutable::parse('2026-06-20 12:00:00');
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => $at->subDays(30),
        'approved_at' => $at->subDay(),
    ]);
    AffiliateVolumeTier::create([
        'program_id' => $program->id,
        'name' => 'Financial tier',
        'min_volume_minor' => 150000,
        'commission_rate_basis_points' => 2000,
        'currency' => 'USD',
    ]);
    $promotion = AffiliateCommissionPromotion::create([
        'program_id' => $program->id,
        'name' => 'Financial promotion',
        'bonus_type' => 'flat',
        'bonus_value' => 500,
        'starts_at' => $at->subDay(),
        'ends_at' => $at->addDay(),
        'max_uses' => 3,
    ]);

    foreach (['USD' => 60000, 'MYR' => 470000] as $currency => $amount) {
        AffiliateConversion::create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'affiliate_program_id' => $program->id,
            'external_reference' => 'FX-HISTORY-' . $currency,
            'subtotal_minor' => $amount,
            'value_minor' => $amount,
            'commission_minor' => 0,
            'commission_currency' => $currency,
            'status' => 'approved',
            'occurred_at' => $at->subDay(),
        ]);
    }

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart, [
        'affiliate_program_id' => (string) $program->getKey(),
    ]);
    $cart->add('fx-posting-item', 'Order item', 100.00, 1);
    $payload = [
        'affiliate_id' => $affiliate->id,
        'affiliate_program_id' => $program->id,
        'external_reference' => 'FX-POSTING-ORDER',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
        'occurred_at' => $at,
    ];

    $record = app(RecordAffiliateConversion::class);
    expect(fn () => $record->record($cart, $payload))->toThrow(FinancialValuationUnavailable::class)
        ->and(AffiliateConversion::query()->where('external_reference', 'FX-POSTING-ORDER')->count())->toBe(0)
        ->and($promotion->refresh()->current_uses)->toBe(0);

    app()->instance(FinancialRevenueRateProvider::class, new class implements FinancialRevenueRateProvider
    {
        public function rate(string $from, string $to, DateTimeInterface $asOf, ?RecordReference $owner): ?string
        {
            return $from === 'MYR' && $to === 'USD' && $asOf->format('Y-m-d') === '2026-06-20'
                ? '0.2127659574468085106382978723404255'
                : null;
        }
    });

    $first = $record->record($cart, $payload);
    expect($first)->not->toBeNull()
        ->and(AffiliateConversion::query()->where('external_reference', 'FX-POSTING-ORDER')->sole()->commission_minor)->toBe(2500)
        ->and($promotion->refresh()->current_uses)->toBe(1);

    app()->forgetInstance(FinancialRevenueRateProvider::class);
    $retry = $record->record($cart, $payload);
    expect($retry?->id)->toBe($first?->id)
        ->and(AffiliateConversion::query()->where('external_reference', 'FX-POSTING-ORDER')->count())->toBe(1)
        ->and(AffiliateConversion::query()->where('external_reference', 'FX-POSTING-ORDER')->sole()->commission_minor)->toBe(2500)
        ->and($promotion->refresh()->current_uses)->toBe(1);
});

it('preserves the engine arbitration winner when policy acceptance is missing', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'ORDER-POLICY-REJECT',
        'name' => 'Order Policy Reject Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $program = AffiliateProgram::create([
        'name' => 'Order Policy Reject Program',
        'slug' => 'order-policy-reject',
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'MYR',
    ]);
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(30),
        'approved_at' => CarbonImmutable::now()->subDays(29),
    ]);

    $policies = app(ProgramPolicyAdministration::class);
    $versionId = $policies->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]);
    $policies->activate($versionId, CarbonImmutable::now()->subDay());

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart, [
        'affiliate_program_id' => (string) $program->getKey(),
    ]);
    $cart->add('order-policy-item', 'Order policy item', 100.00, 1);

    $order = Order::factory()->paid()->create([
        'order_number' => 'ORD-POLICY-REJECT-001',
        'subtotal' => 10000,
        'grand_total' => 10000,
        'currency' => 'MYR',
        'metadata' => [
            'cart_id' => $cart->getId(),
            'affiliate_program_id' => (string) $program->getKey(),
            'network_touch_at' => CarbonImmutable::now()->subHour()->toIso8601String(),
        ],
    ]);

    event(new CommissionAttributionRequired($order));

    $metadata = $order->fresh()->metadata;

    expect(AffiliateConversion::query()->count())->toBe(0)
        ->and($metadata['attribution_winner'] ?? null)->toBe('engine')
        ->and($metadata['attribution_decision_reason'] ?? null)->toBe('last_touch')
        ->and($metadata['attribution_policy_rejection']['policy_version_id'] ?? null)->toBe($versionId)
        ->and($metadata['attribution_policy_rejection']['affiliate_id'] ?? null)->toBe((string) $affiliate->getKey())
        ->and($metadata['attribution_policy_rejection']['reason'] ?? null)->toBe('program_policy_acceptance_required');
});

it('posts order commission at policy terms when acceptance precedes the purchase', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'ORDER-POLICY-ACCEPT',
        'name' => 'Order Policy Accept Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $program = AffiliateProgram::create([
        'name' => 'Order Policy Accept Program',
        'slug' => 'order-policy-accept',
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'MYR',
    ]);
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(30),
        'approved_at' => CarbonImmutable::now()->subDays(29),
    ]);

    $policies = app(ProgramPolicyAdministration::class);
    $versionId = $policies->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]);
    $policies->activate($versionId, CarbonImmutable::now()->subDay());

    CarbonImmutable::setTestNow(CarbonImmutable::now()->subHour());

    try {
        $policies->accept((string) $program->getKey(), $versionId, (string) $affiliate->getKey(), (string) $affiliate->getKey(), 'portal');
    } finally {
        CarbonImmutable::setTestNow(null);
    }

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart, [
        'affiliate_program_id' => (string) $program->getKey(),
    ]);
    $cart->add('order-policy-accept-item', 'Order policy accept item', 100.00, 1);

    $order = Order::factory()->paid()->create([
        'order_number' => 'ORD-POLICY-ACCEPT-001',
        'paid_at' => CarbonImmutable::now(),
        'subtotal' => 10000,
        'grand_total' => 10000,
        'currency' => 'MYR',
        'metadata' => [
            'cart_id' => $cart->getId(),
            'affiliate_program_id' => (string) $program->getKey(),
            'network_touch_at' => CarbonImmutable::now()->subHour()->toIso8601String(),
        ],
    ]);

    event(new CommissionAttributionRequired($order));

    $conversion = AffiliateConversion::query()->sole();
    $metadata = $order->fresh()->metadata;

    expect($conversion->commission_minor)->toBe(2000)
        ->and($conversion->program_policy_version_id)->toBe($versionId)
        ->and($metadata['attribution_winner'] ?? null)->toBe('engine')
        ->and($metadata['attribution_policy_rejection'] ?? null)->toBeNull();
});
