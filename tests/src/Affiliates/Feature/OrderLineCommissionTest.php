<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationEvidence;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationQuery;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionMaturity;
use AIArmada\Affiliates\Features\Conversions\Api\OrderLineRefundReversal;
use AIArmada\Affiliates\Features\Conversions\Api\PurchaseHistoryStatus;
use AIArmada\Affiliates\Features\Conversions\Api\RenewalEvidenceRecord;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\QualifiedConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Conversions\Support\OrderLineBasisCalculator;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Events\OrderRefundRecorded;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\Models\OrderRefund;
use Carbon\CarbonImmutable;

function lineAffiliate(string $code): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => "Line Test {$code}",
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function lineOrderWithItems(string $number, array $items, int $discountTotal = 0, int $shippingTotal = 0): Order
{
    $order = Order::factory()->paid()->create([
        'order_number' => $number,
        'currency' => 'USD',
        'discount_total' => $discountTotal,
        'shipping_total' => $shippingTotal,
        'metadata' => [],
    ]);

    foreach ($items as $item) {
        OrderItem::create(array_merge([
            'order_id' => $order->getKey(),
            'name' => 'Line item',
            'quantity' => 1,
            'unit_price' => 10000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'total' => 10000,
            'currency' => 'USD',
        ], $item));
    }

    return $order->fresh();
}

function dispatchLineOrder(string $code, Order $order): AffiliateConversion
{
    $affiliate = lineAffiliate($code);
    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart);
    $cart->add('line-item-' . $code, 'Line item', 10.00, 1);

    $order->forceFill(['metadata' => ['cart_id' => $cart->getId()]])->save();

    event(new CommissionAttributionRequired($order->fresh()));

    return AffiliateConversion::query()->where('external_reference', $order->order_number)->firstOrFail();
}

test('order lines drive the commission basis and excluded lines earn nothing', function (): void {
    config()->set('affiliates.commissions.line_pricing.excluded', ['skus' => ['EXCLUDED-SKU']]);

    $order = lineOrderWithItems('ORD-LINE-001', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 20000, 'total' => 20000],
        ['sku' => 'EXCLUDED-SKU', 'unit_price' => 10000, 'total' => 10000],
    ]);

    $conversion = dispatchLineOrder('LINE001', $order);

    expect($conversion->value_minor)->toBe(20000)
        ->and($conversion->commission_minor)->toBe(2000)
        ->and($conversion->lines)->toHaveCount(2);

    $excluded = $conversion->lines->firstWhere('sku', 'EXCLUDED-SKU');

    expect($excluded->is_eligible)->toBeFalse()
        ->and($excluded->exclusion_reason)->toBe('excluded_sku')
        ->and($excluded->commission_minor)->toBe(0)
        ->and($conversion->lines->sum('commission_minor'))->toBe(2000);
});

test('order-level discount is apportioned across lines deterministically', function (): void {
    $order = lineOrderWithItems('ORD-LINE-002', [
        ['sku' => 'A-SKU', 'unit_price' => 10001, 'total' => 10001],
        ['sku' => 'B-SKU', 'unit_price' => 10001, 'total' => 10001],
    ], discountTotal: 101);

    $conversion = dispatchLineOrder('LINE002', $order);

    expect($conversion->lines->sum('discount_minor'))->toBe(101)
        ->and($conversion->lines->map->discount_minor->all())->toBe([51, 50])
        ->and($conversion->value_minor)->toBe((10001 - 51) + (10001 - 50));
});

test('line basis calculator honours tax shipping and net revenue options', function (): void {
    $calculator = new OrderLineBasisCalculator;

    $lines = [[
        'key' => 'l1', 'sku' => 'S1', 'quantity' => 2, 'unit_price_minor' => 5000,
        'discount_minor' => 1000, 'tax_minor' => 540, 'net_revenue_minor' => 4000, 'margin_minor' => 1500,
    ]];

    $withTaxAndShipping = $calculator->calculate($lines, 0, 200, [
        'include_discount' => true, 'include_tax' => true, 'include_shipping' => true,
    ]);

    expect($withTaxAndShipping['eligible_basis_minor'])->toBe(10000 - 1000 + 540 + 200)
        ->and($withTaxAndShipping['lines'][0]['net_revenue_minor'])->toBe(4000)
        ->and($withTaxAndShipping['lines'][0]['margin_minor'])->toBe(1500);

    $netRevenue = $calculator->calculate($lines, 0, 0, ['basis_source' => 'net_revenue']);

    expect($netRevenue['eligible_basis_minor'])->toBe(4000);
});

test('partial line refunds reverse proportional commission from the original basis idempotently', function (): void {
    $order = lineOrderWithItems('ORD-LINE-003', [
        ['sku' => 'REFUND-SKU', 'quantity' => 2, 'unit_price' => 10000, 'total' => 20000],
    ]);

    $conversion = dispatchLineOrder('LINE003', $order);
    $line = $conversion->lines->first();

    expect($conversion->commission_minor)->toBe(2000)
        ->and($line->commission_minor)->toBe(2000);

    $reversal = app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => (string) $line->order_line_key, 'quantity' => 1],
    ], 'refund-001');

    expect($reversal->commission_minor)->toBe(-1000)
        ->and($reversal->value_minor)->toBe(-10000);

    $replay = app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => (string) $line->order_line_key, 'quantity' => 1],
    ], 'refund-001');

    expect((string) $replay->getKey())->toBe((string) $reversal->getKey())
        ->and(AffiliateConversion::query()->where('parent_conversion_id', $conversion->getKey())->where('conversion_type', 'adjustment')->count())->toBe(1);

    $second = app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => (string) $line->order_line_key, 'quantity' => 1],
    ], 'refund-002');

    expect($second->commission_minor)->toBe(-1000);

    expect(fn () => app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => (string) $line->order_line_key, 'quantity' => 1],
    ], 'refund-003'))->toThrow(InvalidArgumentException::class);
});

test('rejected and reversed conversions never generate line clawbacks from order refunds', function (string $status): void {
    $order = lineOrderWithItems('ORD-NO-CLAWBACK', [['sku' => 'NO-CLAWBACK']]);
    $conversion = dispatchLineOrder('LINE-TERMINAL', $order);
    $conversion->forceFill(['status' => $status])->save();
    $lines = [['order_line_key' => (string) $conversion->lines->firstOrFail()->order_line_key, 'quantity' => 1]];

    expect(fn () => app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), $lines, 'terminal-refund'))
        ->toThrow(InvalidArgumentException::class);

    $refund = OrderRefund::create([
        'order_id' => $order->getKey(),
        'gateway' => 'manual',
        'amount' => 100,
        'currency' => $order->currency,
        'reason' => 'refund',
        'metadata' => ['affiliate_lines' => $lines],
    ]);
    event(new OrderRefundRecorded($order, 100, 'refund', (string) $refund->getKey(), now()->toIso8601String()));

    expect($conversion->children()->count())->toBe(0);
})->with([RejectedConversion::class, ReversedConversion::class]);

test('native mixed line refunds ignore excluded quantities while preserving eligible clawbacks', function (): void {
    config()->set('affiliates.commissions.line_pricing.excluded', ['skus' => ['EXCLUDED-SKU']]);
    $order = lineOrderWithItems('ORD-MIXED-REFUND', [
        ['sku' => 'GOOD-SKU', 'quantity' => 2, 'total' => 20000],
        ['sku' => 'EXCLUDED-SKU'],
    ]);
    $conversion = dispatchLineOrder('LINE-MIXED-REFUND', $order);
    $good = (string) $conversion->lines->firstWhere('sku', 'GOOD-SKU')->order_line_key;
    $excluded = (string) $conversion->lines->firstWhere('sku', 'EXCLUDED-SKU')->order_line_key;
    $reversal = app(OrderLineRefundReversal::class);
    $otherAffiliate = lineAffiliate('LINE-UNRELATED-REFUND');
    $other = app(CartConversionRecording::class)->recordForOrderPayload([
        'affiliate_id' => (string) $otherAffiliate->getKey(),
        'subject_key' => 'unrelated:' . $order->getKey(),
        'subject_instance' => 'order',
        'external_reference' => $order->order_number,
        'subtotal' => 20000,
        'total' => 20000,
        'commission_currency' => 'USD',
        'lines' => [['key' => $good, 'quantity' => 2, 'unit_price_minor' => 10000]],
    ]);

    expect($other->id)->not->toBe((string) $conversion->getKey());

    expect($reversal->reverseLines((string) $conversion->getKey(), [['order_line_key' => $excluded, 'quantity' => 1]], 'excluded-only'))->toBeNull()
        ->and($conversion->children()->count())->toBe(0)
        ->and(fn () => $reversal->reverseLines((string) $conversion->getKey(), [['order_line_key' => $excluded, 'quantity' => 2]], 'invalid-excluded'))->toThrow(InvalidArgumentException::class);

    $refund = OrderRefund::create([
        'order_id' => $order->getKey(),
        'gateway' => 'manual',
        'amount' => 20000,
        'currency' => $order->currency,
        'reason' => 'mixed refund',
        'metadata' => ['affiliate_lines' => [
            ['order_line_key' => $good, 'quantity' => 1],
            ['order_line_key' => $excluded, 'quantity' => 1],
        ]],
    ]);
    config()->set('affiliates.commissions.line_pricing.enabled', false);
    event(new OrderRefundRecorded($order, 20000, 'mixed refund', (string) $refund->getKey(), now()->toIso8601String()));

    expect($conversion->children()->sole()->commission_minor)->toBe(-1000)
        ->and(AffiliateConversion::query()->findOrFail($other->id)->children()->count())->toBe(0);
});

test('native order maturity releases the net of held line refund adjustments', function (): void {
    config()->set('affiliates.commissions.default_status', 'qualified');
    config()->set('affiliates.commissions.auto_approve', false);

    $order = lineOrderWithItems('ORD-NET-MATURITY', [
        ['sku' => 'NET-MATURITY', 'quantity' => 2, 'total' => 20000],
    ]);
    $conversion = dispatchLineOrder('NET-MATURITY', $order);

    expect($conversion->status->equals(QualifiedConversion::class))->toBeTrue()
        ->and($conversion->commission_minor)->toBe(2000);

    $adjustment = app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => (string) $conversion->lines->sole()->order_line_key, 'quantity' => 1],
    ], 'net-maturity-refund');

    expect($adjustment->commission_minor)->toBe(-1000);

    $conversion->forceFill(['mature_at' => now()->subDay()])->save();
    expect(app(ConversionMaturity::class)->mature((string) $conversion->getKey()))->toBeTrue();

    $balance = AffiliateBalance::query()->where('affiliate_id', $conversion->affiliate_id)
        ->where('payer_reference', $conversion->payer_reference)
        ->where('currency', $conversion->commission_currency)->sole();

    expect($balance->available_minor)->toBe(1000)
        ->and($balance->holding_minor)->toBe(0)
        ->and($balance->lifetime_earnings_minor)->toBe(1000)
        ->and($adjustment->fresh()->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and($adjustment->fresh()->held_minor)->toBe(0)
        ->and(app(ConversionMaturity::class)->mature((string) $conversion->getKey()))->toBeFalse();
});

function lineCommissionProgram(string $slug): AffiliateProgram
{
    return AffiliateProgram::create([
        'name' => 'Line Commission ' . $slug,
        'slug' => $slug . '-' . uniqid(),
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'requires_approval' => false,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'MYR',
    ]);
}

function lineCommissionMembership(Affiliate $affiliate, AffiliateProgram $program): void
{
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subMinutes(2),
        'approved_at' => CarbonImmutable::now()->subMinute(),
    ]);
}

/** @param array<string, mixed> $conditions */
function lineCommissionRule(AffiliateProgram $program, string $name, int $priority, array $conditions, int $value): void
{
    AffiliateCommissionRule::create([
        'program_id' => (string) $program->getKey(),
        'name' => $name,
        'rule_type' => 'product',
        'priority' => $priority,
        'conditions' => $conditions,
        'commission_type' => 'percentage',
        'commission_value' => $value,
        'is_active' => true,
    ]);
}

/** @param array<string, mixed> $metadata */
function dispatchLineOrderWithMetadata(Affiliate $affiliate, Order $order, array $metadata): AffiliateConversion
{
    $cart = app('cart')->getCurrentCart();
    $programId = $metadata['affiliate_program_id'] ?? null;
    app(CartAttribution::class)->attach(
        (string) $affiliate->getKey(),
        $cart,
        is_string($programId) && $programId !== '' ? ['affiliate_program_id' => $programId] : [],
    );
    $cart->add('line-item-' . $affiliate->code, 'Line item', 10.00, 1);

    $order->forceFill(['metadata' => array_merge($order->metadata ?? [], $metadata, ['cart_id' => $cart->getId()])])->save();

    event(new CommissionAttributionRequired($order->fresh()));

    return AffiliateConversion::query()->where('external_reference', $order->order_number)->firstOrFail();
}

test('standalone order line discount apportionment is deterministic by item key', function (): void {
    $affiliate = lineAffiliate('LINE-ORDER');
    $program = lineCommissionProgram('line-order');
    lineCommissionMembership($affiliate, $program);
    lineCommissionRule($program, 'A sku', 100, ['sku' => 'A-SKU'], 10000);
    lineCommissionRule($program, 'B sku', 100, ['sku' => 'B-SKU'], 0);

    $order = lineOrderWithItems('ORD-LINE-ORDER', [
        ['sku' => 'A-SKU', 'unit_price' => 100, 'total' => 100],
        ['sku' => 'B-SKU', 'unit_price' => 100, 'total' => 100],
    ], discountTotal: 5);
    $order->items->firstWhere('sku', 'A-SKU')->forceFill(['id' => 'ffffffff-ffff-4fff-8fff-ffffffffffff'])->save();
    $order->items->firstWhere('sku', 'B-SKU')->forceFill(['id' => '00000000-0000-4000-8000-000000000001'])->save();

    $conversion = dispatchLineOrderWithMetadata($affiliate, $order->fresh(), [
        'affiliate_program_id' => (string) $program->getKey(),
    ]);

    expect($conversion->commission_minor)->toBe(98)
        ->and($conversion->lines->firstWhere('sku', 'B-SKU')->discount_minor)->toBe(3)
        ->and($conversion->lines->firstWhere('sku', 'A-SKU')->discount_minor)->toBe(2);
});

test('standalone cart orders honor explicit affiliate conversion type', function (): void {
    $affiliate = lineAffiliate('LINE-CART-TYPE');
    $program = lineCommissionProgram('line-cart-type');
    lineCommissionMembership($affiliate, $program);
    lineCommissionRule($program, 'Renewal', 90, ['is_renewal' => true], 4000);

    app()->instance(ConversionClassificationReader::class, new class implements ConversionClassificationReader
    {
        public function resolve(ConversionClassificationQuery $query): ?ConversionClassificationEvidence
        {
            return new ConversionClassificationEvidence(
                'subscriptions',
                PurchaseHistoryStatus::Repeat,
                new RenewalEvidenceRecord('ORIGINAL-REF', 'sub-123', 'renewal:1'),
                'history:renewal',
            );
        }
    });

    $order = lineOrderWithItems('ORD-LINE-CART-TYPE', [
        ['sku' => 'GOOD-SKU', 'unit_price' => 10000, 'total' => 10000],
    ]);
    $order->forceFill([
        'customer_type' => 'user',
        'customer_id' => '44444444-4444-4444-8444-444444444444',
    ])->save();

    $conversion = dispatchLineOrderWithMetadata($affiliate, $order, [
        'affiliate_program_id' => (string) $program->getKey(),
        'affiliate_conversion_type' => 'renewal',
    ]);

    expect($conversion->commission_minor)->toBe(4000);
});
