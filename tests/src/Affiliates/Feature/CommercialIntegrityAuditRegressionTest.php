<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionDistribution;
use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Conversions\Actions\RecordConversionDecision;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationEvidence;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationQuery;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionDecisionReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionMaturity;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionQualification;
use AIArmada\Affiliates\Features\Conversions\Api\OrderLineRefundReversal;
use AIArmada\Affiliates\Features\Conversions\Api\PayoutConversionSelection;
use AIArmada\Affiliates\Features\Conversions\Api\PurchaseHistoryStatus;
use AIArmada\Affiliates\Features\Conversions\Api\RenewalEvidenceRecord;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\QualifiedConversion;
use AIArmada\Affiliates\Features\Conversions\Support\MinorApportioner;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Events\OrderRefundRecorded;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\Models\OrderRefund;
use Carbon\CarbonImmutable;

function auditAffiliate(string $code): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => "Audit Test {$code}",
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function auditProgram(string $slug, int $defaultBp = 1000): AffiliateProgram
{
    return AffiliateProgram::create([
        'name' => 'Audit ' . $slug,
        'slug' => $slug,
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => $defaultBp,
        'currency' => 'USD',
    ]);
}

function auditMembership(Affiliate $affiliate, AffiliateProgram $program): void
{
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(30),
        'approved_at' => CarbonImmutable::now()->subDays(29),
    ]);
}

function auditOrder(string $number, array $items, array $metadata = [], array $orderAttributes = []): Order
{
    $subtotal = array_sum(array_map(static fn (array $item): int => (int) ($item['unit_price'] ?? 10000) * (int) ($item['quantity'] ?? 1), $items));

    $order = Order::factory()->paid()->create(array_merge([
        'order_number' => $number,
        'metadata' => $metadata,
        'currency' => 'USD',
        'subtotal' => $subtotal,
        'discount_total' => 0,
        'shipping_total' => 0,
        'tax_total' => 0,
        'grand_total' => $subtotal,
    ], $orderAttributes));

    foreach ($items as $item) {
        OrderItem::create(array_merge([
            'order_id' => $order->getKey(),
            'name' => 'Audit item',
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

test('mixed-rate orders price each line with its matched rule and refund from the original line', function (): void {
    $program = auditProgram('audit-mixed');
    $affiliate = auditAffiliate('AUD001');
    auditMembership($affiliate, $program);

    AffiliateCommissionRule::create([
        'program_id' => (string) $program->getKey(),
        'name' => 'Premium SKU rate',
        'conditions' => ['sku' => 'PREMIUM'],
        'rule_type' => 'product',
        'commission_type' => 'percentage',
        'commission_value' => 3000,
        'is_active' => true,
        'priority' => 1,
    ]);

    $order = auditOrder('ORD-AUD-001', [
        ['sku' => 'PREMIUM', 'unit_price' => 10000, 'total' => 10000],
        ['sku' => 'STANDARD', 'unit_price' => 10000, 'total' => 10000],
    ]);

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart, [
        'affiliate_program_id' => (string) $program->getKey(),
    ]);
    $cart->add('audit-item', 'Audit item', 10.00, 1);
    $order->forceFill(['metadata' => [
        'cart_id' => $cart->getId(),
        'affiliate_program_id' => (string) $program->getKey(),
    ]])->save();

    event(new CommissionAttributionRequired($order->fresh()));

    $conversion = AffiliateConversion::query()->where('external_reference', 'ORD-AUD-001')->firstOrFail();

    expect($conversion->commission_minor)->toBe(4000)
        ->and($conversion->lines->firstWhere('sku', 'PREMIUM')->commission_minor)->toBe(3000)
        ->and($conversion->lines->firstWhere('sku', 'STANDARD')->commission_minor)->toBe(1000);

    $replay = app(ConversionDecisionReader::class)->replay((string) $conversion->getKey());

    expect($replay['hash_matches'])->toBeTrue()
        ->and($replay['commission_matches'])->toBeTrue();

    $premiumKey = (string) $conversion->lines->firstWhere('sku', 'PREMIUM')->order_line_key;
    $adjustment = app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => $premiumKey, 'quantity' => 1],
    ], 'audit-refund-001');

    expect($adjustment->commission_minor)->toBe(-3000);
});

test('delayed events keep the frozen policy version effective at occurrence time', function (): void {
    $program = auditProgram('audit-frozen');
    $affiliate = auditAffiliate('AUD002');
    $admin = app(ProgramPolicyAdministration::class);

    $v1 = $admin->createDraft((string) $program->getKey(), ['commission_type' => 'percentage', 'commission_value' => 2000]);
    $admin->activate($v1, CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $v2 = $admin->createDraft((string) $program->getKey(), ['commission_type' => 'percentage', 'commission_value' => 3000]);
    $admin->activate($v2, CarbonImmutable::parse('2026-07-01T00:00:00Z'));

    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::parse('2025-12-01T00:00:00Z'),
        'approved_at' => CarbonImmutable::parse('2025-12-15T00:00:00Z'),
    ]);

    $cart = app('cart')->getCurrentCart();
    $data = app(CartConversionRecording::class)->record($cart, [
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => 'AUD-FROZEN-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
        'occurred_at' => CarbonImmutable::parse('2026-03-01T00:00:00Z'),
    ]);

    expect($data->commissionMinor)->toBe(2000)
        ->and(AffiliateConversion::query()->findOrFail($data->id)->program_policy_version_id)->toBe($v1);
});

test('policy activation rejects inverted effective ranges and malformed terms are refused', function (): void {
    $program = auditProgram('audit-activation');
    $admin = app(ProgramPolicyAdministration::class);

    $first = $admin->createDraft((string) $program->getKey(), ['commission_type' => 'percentage', 'commission_value' => 1500]);
    $admin->activate($first, CarbonImmutable::parse('2026-07-01T00:00:00Z'));

    $second = $admin->createDraft((string) $program->getKey(), ['commission_type' => 'percentage', 'commission_value' => 2000]);

    expect(fn () => $admin->activate($second, CarbonImmutable::parse('2026-01-01T00:00:00Z')))
        ->toThrow(LogicException::class);

    expect(fn () => $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'budgets' => ['currency' => 'USD', 'period' => 'monthly', 'program_minor' => -5],
    ]))->toThrow(InvalidArgumentException::class);

    expect(fn () => $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'unknown_term' => true,
    ]))->toThrow(InvalidArgumentException::class);
});

test('acceptance must precede the conversion event and require membership', function (): void {
    $program = auditProgram('audit-acceptance');
    $affiliate = auditAffiliate('AUD003');
    $admin = app(ProgramPolicyAdministration::class);

    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]);
    $admin->activate($versionId, CarbonImmutable::now()->subDays(60));

    expect(fn () => $admin->accept((string) $program->getKey(), $versionId, (string) $affiliate->getKey(), (string) $affiliate->getKey(), 'portal'))
        ->toThrow(LogicException::class);

    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(32),
        'approved_at' => CarbonImmutable::now()->subDays(31),
    ]);
    $admin->accept((string) $program->getKey(), $versionId, (string) $affiliate->getKey(), (string) $affiliate->getKey(), 'portal');

    $cart = app('cart')->getCurrentCart();

    expect(fn () => app(CartConversionRecording::class)->record($cart, [
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => 'AUD-BEFORE-ACCEPT',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
        'occurred_at' => CarbonImmutable::now()->subDays(30),
    ]))->toThrow(LogicException::class);
});

test('untrusted payload line pricing cannot override the accepted policy', function (): void {
    $program = auditProgram('audit-payload');
    $affiliate = auditAffiliate('AUD004');
    $admin = app(ProgramPolicyAdministration::class);

    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'line_pricing' => ['excluded' => ['skus' => ['BLOCKED-SKU']]],
    ]);
    $admin->activate($versionId, CarbonImmutable::now()->subDay());

    auditMembership($affiliate, $program);

    $cart = app('cart')->getCurrentCart();
    $data = app(CartConversionRecording::class)->record($cart, [
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => 'AUD-PAYLOAD-1',
        'conversion_type' => 'purchase',
        'subtotal' => 20000,
        'total' => 20000,
        'commission_currency' => 'USD',
        'line_pricing' => ['excluded' => ['skus' => []]],
        'lines' => [
            ['key' => 'l1', 'sku' => 'GOOD', 'quantity' => 1, 'unit_price_minor' => 10000, 'discount_minor' => 0, 'tax_minor' => 0],
            ['key' => 'l2', 'sku' => 'BLOCKED-SKU', 'quantity' => 1, 'unit_price_minor' => 10000, 'discount_minor' => 0, 'tax_minor' => 0],
        ],
        'order_discount_minor' => 0,
        'order_shipping_minor' => 0,
    ]);

    $conversion = AffiliateConversion::query()->findOrFail($data->id);

    expect($conversion->value_minor)->toBe(10000)
        ->and($conversion->lines->firstWhere('sku', 'BLOCKED-SKU')->is_eligible)->toBeFalse();
});

test('assignment claims are enforced before financial creation at event time', function (): void {
    $affiliate = auditAffiliate('AUD005');
    $admin = app(CustomerAssignmentAdministration::class);
    $admin->assign((string) $affiliate->getKey(), null, 'user', 'audit-cust-1', [
        'consent' => ['given_at' => '2026-01-01T00:00:00Z', 'source' => 'checkout'],
        'conversion_limit' => 1,
        'expires_at' => CarbonImmutable::now()->addDay(),
    ]);

    $cart = app('cart')->getCurrentCart();
    $recording = app(CartConversionRecording::class);

    $first = $recording->record($cart, [
        'customer_type' => 'user',
        'customer_id' => 'audit-cust-1',
        'external_reference' => 'AUD-CLAIM-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
    ]);

    expect($first)->not->toBeNull();

    $second = $recording->record($cart, [
        'customer_type' => 'user',
        'customer_id' => 'audit-cust-1',
        'external_reference' => 'AUD-CLAIM-2',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
    ]);

    expect($second)->toBeNull()
        ->and(AffiliateConversion::query()->where('external_reference', 'AUD-CLAIM-2')->count())->toBe(0);
});

test('native orders without a live cart record through customer assignments including renewals', function (): void {
    $affiliate = auditAffiliate('AUD006');
    $admin = app(CustomerAssignmentAdministration::class);
    $assignmentId = $admin->assign((string) $affiliate->getKey(), null, 'user', '11111111-1111-4111-8111-111111111111', [
        'consent' => ['given_at' => '2026-01-01T00:00:00Z', 'source' => 'checkout'],
        'conversion_limit' => 2,
    ]);

    $firstOrder = auditOrder('ORD-AUD-002', [
        ['sku' => 'RENEW-SKU', 'unit_price' => 10000, 'total' => 10000],
    ], [], ['customer_type' => 'user', 'customer_id' => '11111111-1111-4111-8111-111111111111']);

    event(new CommissionAttributionRequired($firstOrder));

    $first = AffiliateConversion::query()->where('external_reference', 'ORD-AUD-002')->first();

    expect($first)->not->toBeNull()
        ->and($first->customer_assignment_id)->toBe($assignmentId)
        ->and($first->affiliate_id)->toBe((string) $affiliate->getKey());

    app()->instance(ConversionClassificationReader::class, new class implements ConversionClassificationReader
    {
        public function resolve(ConversionClassificationQuery $query): ?ConversionClassificationEvidence
        {
            if ($query->eventReference !== 'ORD-AUD-003' || $query->claimedRenewalOf !== 'ORD-AUD-002') {
                return null;
            }

            return new ConversionClassificationEvidence(
                'audit-renewal-source',
                PurchaseHistoryStatus::Repeat,
                new RenewalEvidenceRecord('ORD-AUD-002', null, 'attested:ORD-AUD-003'),
                'audit-renewal-evidence:ORD-AUD-003',
            );
        }
    });

    $renewalOrder = auditOrder('ORD-AUD-003', [
        ['sku' => 'RENEW-SKU', 'unit_price' => 10000, 'total' => 10000],
    ], ['renewal_of' => 'ORD-AUD-002'], ['customer_type' => 'user', 'customer_id' => '11111111-1111-4111-8111-111111111111']);

    event(new CommissionAttributionRequired($renewalOrder));

    $renewal = AffiliateConversion::query()->where('external_reference', 'ORD-AUD-003')->first();

    expect($renewal)->not->toBeNull()
        ->and($renewal->conversion_type)->toBe('renewal');

    $decision = app(ConversionDecisionReader::class)->decisionFor((string) $renewal->getKey());

    expect($decision->snapshot['renewal_of'] ?? null)->toBe('ORD-AUD-002')
        ->and($decision->snapshot['pricing_context']['is_renewal'] ?? null)->toBeTrue()
        ->and($decision->snapshot['pricing_context']['renewal_evidence_source'] ?? null)->toBe('audit-renewal-source');

    $refund = OrderRefund::create([
        'order_id' => $renewalOrder->getKey(),
        'gateway' => 'manual',
        'amount' => 10000,
        'currency' => $renewalOrder->currency,
        'reason' => 'renewal refund',
        'metadata' => ['affiliate_lines' => [['order_line_key' => (string) $renewal->lines()->sole()->order_line_key, 'quantity' => 1]]],
    ]);

    event(new OrderRefundRecorded($renewalOrder, 10000, 'renewal refund', (string) $refund->getKey(), now()->toIso8601String()));

    expect($renewal->children()->sole()->commission_minor)->toBe(-$renewal->commission_minor)
        ->and($first->children()->count())->toBe(0);
});

test('weighted apportionment conserves totals deterministically', function (): void {
    expect(MinorApportioner::apportionWeightedTotals([33.333, 33.333, 33.334]))->toBe([33, 33, 34])
        ->and(array_sum(MinorApportioner::apportionWeightedTotals([33.333, 33.333, 33.334])))->toBe(100)
        ->and(MinorApportioner::apportionWeightedTotals([0.5, 0.5]))->toBe([1, 0])
        ->and(MinorApportioner::apportionWeightedTotals([1000.0]))->toBe([1000])
        ->and(MinorApportioner::apportion(3000000000, [3000000000, 3000000000]))->toBe([1500000000, 1500000000])
        ->and(MinorApportioner::apportion(1, [1, 1]))->toBe([1, 0]);
});

test('multi-touch line allocations conserve both beneficiary totals and line totals and replay exact rounding', function (): void {
    $first = auditAffiliate('AUD-MATRIX-A');
    $second = auditAffiliate('AUD-MATRIX-B');
    $program = auditProgram('audit-matrix', 10000);
    $distribution = Mockery::mock(AttributionDistribution::class);
    $distribution->shouldReceive('distribute')->andReturn([(string) $first->getKey() => 0.5, (string) $second->getKey() => 0.5]);
    app()->instance(AttributionDistribution::class, $distribution);

    auditMembership($first, $program);
    auditMembership($second, $program);

    $cart = app('cart')->getCurrentCart();
    app(CartConversionRecording::class)->record($cart, [
        'affiliate_id' => (string) $first->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => 'AUD-MATRIX',
        'conversion_type' => 'purchase',
        'subtotal' => 2,
        'total' => 2,
        'commission_currency' => 'USD',
        'lines' => [
            ['key' => 'a', 'quantity' => 1, 'unit_price_minor' => 1],
            ['key' => 'b', 'quantity' => 1, 'unit_price_minor' => 1],
        ],
    ]);

    $conversions = AffiliateConversion::query()->where('external_reference', 'AUD-MATRIX')->get();
    expect($conversions)->toHaveCount(2);
    $reader = app(ConversionDecisionReader::class);

    foreach ($conversions as $conversion) {
        expect($conversion->commission_minor)->toBe(1)
            ->and($conversion->lines->sum('commission_minor'))->toBe(1)
            ->and($conversion->value_minor)->toBe(1)
            ->and($conversion->lines->sum('basis_minor'))->toBe(1)
            ->and($reader->replay((string) $conversion->getKey())['commission_matches'])->toBeTrue();

        $refund = app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
            ['order_line_key' => 'a', 'quantity' => 1],
            ['order_line_key' => 'b', 'quantity' => 1],
        ], 'AUD-MATRIX-REFUND');

        expect($refund->commission_minor)->toBe(-1)
            ->and($refund->value_minor)->toBe(-1);
    }

    foreach (['a', 'b'] as $key) {
        expect($conversions->sum(fn (AffiliateConversion $conversion): int => (int) $conversion->lines->where('order_line_key', $key)->sum('commission_minor')))->toBe(1)
            ->and($conversions->sum(fn (AffiliateConversion $conversion): int => (int) $conversion->lines->where('order_line_key', $key)->sum('basis_minor')))->toBe(1);
    }
});

test('one minor unit across equal commercial weights replays the original remainder winner', function (): void {
    $first = auditAffiliate('AUD-REPLAY-A');
    $second = auditAffiliate('AUD-REPLAY-B');
    $distribution = Mockery::mock(AttributionDistribution::class);
    $distribution->shouldReceive('distribute')->andReturn([(string) $first->getKey() => 0.5, (string) $second->getKey() => 0.5]);
    app()->instance(AttributionDistribution::class, $distribution);

    app(CartConversionRecording::class)->record(app('cart')->getCurrentCart(), [
        'affiliate_id' => (string) $first->getKey(),
        'external_reference' => 'AUD-REPLAY',
        'conversion_type' => 'purchase',
        'subtotal' => 10,
        'total' => 10,
        'commission' => 1,
        'commission_currency' => 'USD',
    ]);

    $conversions = AffiliateConversion::query()->where('external_reference', 'AUD-REPLAY')->get();
    expect($conversions)->toHaveCount(2)
        ->and($conversions->pluck('commission_minor')->sort()->values()->all())->toBe([0, 1]);

    foreach ($conversions as $conversion) {
        expect(app(ConversionDecisionReader::class)->replay((string) $conversion->getKey())['commission_matches'])->toBeTrue();
    }
});

test('accepted policy blocks configured and direct approval until qualification and maturity and holds block payout', function (): void {
    $program = auditProgram('audit-gate');
    $affiliate = auditAffiliate('AUD-GATE');
    $admin = app(ProgramPolicyAdministration::class);
    $version = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'qualification_event' => 'delivered',
        'maturity_days' => 2,
    ]);
    $admin->activate($version, CarbonImmutable::now()->subDays(10));
    config()->set('affiliates.commissions.default_status', 'approved');

    auditMembership($affiliate, $program);

    $data = app(CartConversionRecording::class)->record(app('cart')->getCurrentCart(), [
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => 'AUD-GATE',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
        'occurred_at' => CarbonImmutable::now()->subDays(5),
    ]);
    $conversion = AffiliateConversion::query()->findOrFail($data->id);

    expect($conversion->status->equals(PendingConversion::class))->toBeTrue()
        ->and(fn () => $conversion->forceFill(['status' => ApprovedConversion::class])->save())->toThrow(LogicException::class);

    $qualification = app(ConversionQualification::class);
    $qualification->recordQualificationEvent($data->id, 'delivered', CarbonImmutable::now()->subDays(3));
    $conversion->refresh();
    expect($conversion->status->equals(QualifiedConversion::class))->toBeTrue()
        ->and($conversion->forceFill(['status' => ApprovedConversion::class])->save())->toBeTrue();

    $qualification->placeHold($data->id, 'chargeback review');
    $connection = $conversion->getConnection();

    expect(fn () => $connection->transaction(fn () => app(PayoutConversionSelection::class)->manual([$data->id], spl_object_id($connection))))
        ->toThrow(InvalidArgumentException::class, 'blocked by its accepted policy');
    $qualification->releaseHold($data->id);
    expect($connection->transaction(fn () => app(PayoutConversionSelection::class)->manual([$data->id], spl_object_id($connection)))->totalMinor)->toBe(1000);
});

test('line replay verifies pricing inputs and stored line allocations independently of the snapshot hash', function (): void {
    $program = auditProgram('audit-replay-pricing');
    $affiliate = auditAffiliate('AUD-REPLAY-PRICING');
    auditMembership($affiliate, $program);
    $data = app(CartConversionRecording::class)->record(app('cart')->getCurrentCart(), [
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => 'AUD-REPLAY-PRICING',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
        'lines' => [['key' => 'priced', 'quantity' => 1, 'unit_price_minor' => 10000]],
    ]);
    $reader = app(ConversionDecisionReader::class);
    $conversion = AffiliateConversion::query()->findOrFail($data->id);
    $decision = $conversion->decision;
    expect($reader->replay($data->id)['commission_matches'])->toBeTrue();

    $snapshot = $decision->snapshot;
    $snapshot['mode_params']['lines'][0]['base_minor'] = 999;
    $decision->getConnection()->table($decision->getTable())->where('id', $decision->getKey())->update([
        'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        'replay_hash' => RecordConversionDecision::hash($snapshot),
    ]);

    expect($reader->replay($data->id)['hash_matches'])->toBeTrue()
        ->and($reader->replay($data->id)['commission_matches'])->toBeFalse();
});

test('uplines inherit qualification and cannot mature ahead of the original conversion', function (): void {
    config([
        'affiliates.payouts.multi_level.enabled' => true,
        'affiliates.payouts.multi_level.levels' => [0.1],
        'affiliates.commissions.default_status' => 'approved',
    ]);
    $parent = auditAffiliate('AUD-UPLINE-PARENT');
    $child = auditAffiliate('AUD-UPLINE-CHILD');
    $child->forceFill(['parent_affiliate_id' => $parent->id])->save();
    $program = auditProgram('audit-upline-policy');
    $admin = app(ProgramPolicyAdministration::class);
    $version = $admin->createDraft($program->id, [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'qualification_event' => 'delivered',
        'maturity_days' => 2,
    ]);
    $now = CarbonImmutable::now()->startOfSecond();
    $admin->activate($version, $now->subDays(10));

    auditMembership($child, $program);

    $data = app(CartConversionRecording::class)->record(app('cart')->getCurrentCart(), [
        'affiliate_id' => $child->id,
        'affiliate_program_id' => $program->id,
        'external_reference' => 'AUD-UPLINE-POLICY',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
        'occurred_at' => $now->subDays(5),
    ]);
    $base = AffiliateConversion::query()->findOrFail($data->id);
    $upline = AffiliateConversion::query()->where('affiliate_id', $parent->id)->where('channel', 'upline')->sole();
    $balance = AffiliateBalance::query()->where('affiliate_id', $parent->id)->where('currency', 'USD')->sole();
    $maturity = app(ConversionMaturity::class);

    expect($base->status->equals(PendingConversion::class))->toBeTrue()
        ->and($upline->status->equals(PendingConversion::class))->toBeTrue()
        ->and($upline->program_policy_version_id)->toBe($version)
        ->and($balance->available_minor)->toBe(0)
        ->and($balance->holding_minor)->toBe(100);

    expect(app(ConversionQualification::class)->recordQualificationEvent($base->id, 'delivered', $now->subDays(3)))->toBeTrue()
        ->and($upline->fresh()->status->equals(QualifiedConversion::class))->toBeTrue()
        ->and($maturity->mature($upline->id))->toBeFalse()
        ->and($maturity->mature($base->id))->toBeTrue()
        ->and($maturity->mature($upline->id))->toBeTrue()
        ->and($balance->fresh()->available_minor)->toBe(100)
        ->and($balance->fresh()->holding_minor)->toBe(0);
});

test('replaying an allocation that excludes the primary affiliate does not consume promotion quota', function (): void {
    $primary = auditAffiliate('AUD-QUOTA-PRIMARY');
    $winner = auditAffiliate('AUD-QUOTA-WINNER');
    $program = auditProgram('audit-quota-replay');
    $distribution = Mockery::mock(AttributionDistribution::class);
    $distribution->shouldReceive('distribute')->andReturn([$winner->id => 1.0]);
    app()->instance(AttributionDistribution::class, $distribution);
    $promotion = AffiliateCommissionPromotion::create([
        'program_id' => $program->id,
        'name' => 'Replay quota',
        'bonus_type' => 'flat',
        'bonus_value' => 250,
        'conditions' => [],
        'starts_at' => CarbonImmutable::now()->subDay(),
        'ends_at' => CarbonImmutable::now()->addDay(),
        'max_uses' => 2,
        'current_uses' => 0,
    ]);
    auditMembership($primary, $program);
    auditMembership($winner, $program);
    $recording = app(CartConversionRecording::class);
    $cart = app('cart')->getCurrentCart();
    $payload = [
        'affiliate_id' => $primary->id,
        'affiliate_program_id' => $program->id,
        'external_reference' => 'AUD-QUOTA-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
    ];

    $first = $recording->record($cart, $payload);
    $replay = $recording->record($cart, $payload);

    expect($first->affiliateId)->toBe($winner->id)
        ->and($replay->id)->toBe($first->id)
        ->and($first->commissionMinor)->toBe(1250)
        ->and($promotion->fresh()->current_uses)->toBe(1);

    $second = $recording->record($cart, array_replace($payload, ['external_reference' => 'AUD-QUOTA-2']));

    expect($second->commissionMinor)->toBe(1250)
        ->and($promotion->fresh()->current_uses)->toBe(2);
});

test('conversion decision hash preserves canonical sha256 output and throws on invalid utf8', function (): void {
    $snapshot = [
        'path' => 'https://example.test/promo',
        'note' => 'café',
        'alpha' => ['z' => 1, 'a' => 2],
    ];
    $canonical = [
        'alpha' => ['a' => 2, 'z' => 1],
        'note' => 'café',
        'path' => 'https://example.test/promo',
    ];
    $expected = hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

    expect(RecordConversionDecision::hash($snapshot))->toBe($expected)
        ->and(fn (): string => RecordConversionDecision::hash(['bad' => "\xB1\x31"]))
        ->toThrow(JsonException::class);
});
