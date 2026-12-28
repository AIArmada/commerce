<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentReader;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionDecisionReader;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAllocationEvidence;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Payouts\States\PendingPayout;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliatePolicyAcceptance;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

function thirdAuditAffiliate(string $code): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => "Third Audit {$code}",
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function thirdAuditProgram(string $slug): AffiliateProgram
{
    return AffiliateProgram::create([
        'name' => 'Third Audit ' . $slug,
        'slug' => $slug,
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'USD',
    ]);
}

function thirdAuditActivatePolicy(AffiliateProgram $program): string
{
    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
    ]);
    $admin->activate($versionId, CarbonImmutable::now()->subDay());

    return $versionId;
}

function thirdAuditOrder(string $number, array $metadata, ?string $customerId = null): Order
{
    $order = Order::factory()->paid()->create([
        'order_number' => $number,
        'metadata' => $metadata,
        'currency' => 'USD',
        'subtotal' => 10000,
        'discount_total' => 0,
        'shipping_total' => 0,
        'tax_total' => 0,
        'grand_total' => 10000,
        'customer_type' => $customerId !== null ? 'user' : null,
        'customer_id' => $customerId,
    ]);

    OrderItem::create([
        'order_id' => $order->getKey(),
        'name' => 'Third audit item',
        'sku' => 'STD-SKU',
        'quantity' => 1,
        'unit_price' => 10000,
        'discount_amount' => 0,
        'tax_amount' => 0,
        'total' => 10000,
        'currency' => 'USD',
    ]);

    return $order->fresh();
}

function thirdAuditRecordLines(Affiliate $affiliate, AffiliateProgram $program, string $reference, array $lines): AffiliateConversion
{
    AffiliateProgramMembership::query()->createOrFirst([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
    ], [
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(2),
        'approved_at' => CarbonImmutable::now()->subDay(),
    ]);

    $cart = app('cart')->getCurrentCart();
    $data = app(CartConversionRecording::class)->record($cart, [
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => $reference,
        'conversion_type' => 'purchase',
        'subtotal' => 20000,
        'total' => 20000,
        'commission_currency' => 'USD',
        'line_pricing' => ['excluded' => ['skus' => []]],
        'lines' => $lines,
        'order_discount_minor' => 0,
        'order_shipping_minor' => 0,
    ]);

    return AffiliateConversion::query()->findOrFail($data->id);
}

test('policy activation is owner-scoped and cross-owner activation fails', function (): void {
    config()->set('affiliates.owner.enabled', true);
    config()->set('affiliates.owner.include_global', false);
    config()->set('affiliates.owner.auto_assign_on_create', false);

    $ownerModel = function (?Model $owner): void {
        app()->instance(OwnerResolverInterface::class, new class($owner) implements OwnerResolverInterface
        {
            public function __construct(private readonly ?Model $owner) {}

            public function resolve(): ?RecordReference
            {
                return $this->owner !== null ? EloquentRecordReference::fromModel($this->owner) : null;
            }
        });
    };

    $ownerAProgram = thirdAuditProgram('third-audit-owner-a');
    $ownerBProgram = thirdAuditProgram('third-audit-owner-b');
    $ownerA = $ownerAProgram;
    $ownerB = $ownerBProgram;

    $ownerModel($ownerA);

    $program = new AffiliateProgram([
        'name' => 'Third Audit third-audit-owner-target',
        'slug' => 'third-audit-owner-target',
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'USD',
    ]);
    $program->forceFill([
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => $ownerA->getKey(),
    ]);
    $program->save();

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
    ]);

    $ownerModel($ownerB);

    expect(fn () => $admin->activate($versionId, CarbonImmutable::now()))
        ->toThrow(ModelNotFoundException::class);

    $ownerModel($ownerA);

    $admin->activate($versionId, CarbonImmutable::now()->subDay());
});

test('policy acceptance binds the accepting actor and rejects impersonation', function (): void {
    $program = thirdAuditProgram('third-audit-accept');
    thirdAuditActivatePolicy($program);
    $versionId = AffiliatePolicyVersionIdFor($program);

    $affiliate = thirdAuditAffiliate('THD001');
    $stranger = thirdAuditAffiliate('THD002');

    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(30),
        'approved_at' => CarbonImmutable::now()->subDays(29),
    ]);

    $admin = app(ProgramPolicyAdministration::class);

    expect(fn () => $admin->accept(
        (string) $program->getKey(),
        $versionId,
        (string) $affiliate->getKey(),
        (string) $stranger->getKey(),
        'portal',
    ))->toThrow(LogicException::class);

    $admin->accept(
        (string) $program->getKey(),
        $versionId,
        (string) $affiliate->getKey(),
        (string) $affiliate->getKey(),
        'portal',
    );

    $acceptance = AffiliatePolicyAcceptance::query()->firstOrFail();

    expect($acceptance->accepted_by_type)->toBe('affiliate')
        ->and($acceptance->accepted_by_id)->toBe((string) $affiliate->getKey())
        ->and($acceptance->acceptance_source)->toBe('portal');
});

function AffiliatePolicyVersionIdFor(AffiliateProgram $program): string
{
    return (string) AffiliateProgramPolicyVersion::query()
        ->where('program_id', (string) $program->getKey())
        ->where('status', 'active')
        ->value('id');
}

test('frozen rate policy prices from activation capture despite later rule edits', function (): void {
    $program = thirdAuditProgram('third-audit-frozen');
    $affiliate = thirdAuditAffiliate('THD003');

    $rule = AffiliateCommissionRule::create([
        'program_id' => (string) $program->getKey(),
        'name' => 'Frozen SKU rate',
        'conditions' => ['sku' => 'FROZEN-SKU'],
        'rule_type' => 'product',
        'commission_type' => 'percentage',
        'commission_value' => 3000,
        'is_active' => true,
        'priority' => 1,
    ]);

    $versionId = thirdAuditActivatePolicy($program);

    $rule->forceFill(['commission_value' => 9000])->save();

    $conversion = thirdAuditRecordLines($affiliate, $program, 'THD-FROZEN-1', [
        ['key' => 'l1', 'sku' => 'FROZEN-SKU', 'quantity' => 1, 'unit_price_minor' => 10000, 'discount_minor' => 0, 'tax_minor' => 0],
    ]);

    expect($conversion->program_policy_version_id)->toBe($versionId)
        ->and($conversion->commission_minor)->toBe(3000);

    $decision = app(ConversionDecisionReader::class)->decisionFor((string) $conversion->getKey());

    expect($decision->snapshot['mode_params']['schedule_metadata']['rate_policy_frozen'] ?? null)->toBeTrue();
});

test('fixed commissions and promotions apply once per event across lines', function (): void {
    $program = thirdAuditProgram('third-audit-fixed');
    $affiliate = thirdAuditAffiliate('THD004');

    AffiliateCommissionRule::create([
        'program_id' => (string) $program->getKey(),
        'name' => 'Fixed bundle fee',
        'conditions' => ['sku' => ['in' => ['FIX-A', 'FIX-B']]],
        'rule_type' => 'product',
        'commission_type' => 'fixed',
        'commission_value' => 500,
        'is_active' => true,
        'priority' => 1,
    ]);

    $promotion = AffiliateCommissionPromotion::create([
        'program_id' => (string) $program->getKey(),
        'name' => 'Flat event bonus',
        'bonus_type' => 'flat',
        'bonus_value' => 250,
        'conditions' => [],
        'starts_at' => CarbonImmutable::now()->subDay(),
        'ends_at' => CarbonImmutable::now()->addDay(),
        'max_uses' => 1,
        'current_uses' => 0,
    ]);

    thirdAuditActivatePolicy($program);

    $conversion = thirdAuditRecordLines($affiliate, $program, 'THD-FIXED-1', [
        ['key' => 'l1', 'sku' => 'FIX-A', 'quantity' => 1, 'unit_price_minor' => 10000, 'discount_minor' => 0, 'tax_minor' => 0],
        ['key' => 'l2', 'sku' => 'FIX-B', 'quantity' => 1, 'unit_price_minor' => 10000, 'discount_minor' => 0, 'tax_minor' => 0],
    ]);

    expect($conversion->commission_minor)->toBe(750)
        ->and((int) $conversion->lines->sum('commission_minor'))->toBe(750)
        ->and($promotion->fresh()->current_uses)->toBe(1);
});

test('maximum commission caps apply once per event across lines', function (): void {
    config(['affiliates.commissions.maximum_minor' => 4000]);

    $program = thirdAuditProgram('third-audit-cap');
    $affiliate = thirdAuditAffiliate('THD005');

    AffiliateCommissionRule::create([
        'program_id' => (string) $program->getKey(),
        'name' => 'Full rate',
        'conditions' => [],
        'rule_type' => 'program',
        'commission_type' => 'percentage',
        'commission_value' => 10000,
        'is_active' => true,
        'priority' => 1,
    ]);

    thirdAuditActivatePolicy($program);

    $conversion = thirdAuditRecordLines($affiliate, $program, 'THD-CAP-1', [
        ['key' => 'l1', 'sku' => 'CAP-A', 'quantity' => 1, 'unit_price_minor' => 10000, 'discount_minor' => 0, 'tax_minor' => 0],
        ['key' => 'l2', 'sku' => 'CAP-B', 'quantity' => 1, 'unit_price_minor' => 10000, 'discount_minor' => 0, 'tax_minor' => 0],
    ]);

    expect($conversion->commission_minor)->toBe(4000)
        ->and((int) $conversion->lines->sum('commission_minor'))->toBe(4000);
});

test('cartless orders arbitrate before posting against newer network touches', function (): void {
    $affiliate = thirdAuditAffiliate('THD006');
    $customerId = '22222222-2222-4222-8222-222222222222';

    $assignmentId = app(CustomerAssignmentAdministration::class)->assign(
        (string) $affiliate->getKey(),
        null,
        'user',
        $customerId,
        [
            'consent' => ['given_at' => '2026-01-01T00:00:00Z', 'source' => 'checkout'],
            'expires_at' => CarbonImmutable::now()->addDay(),
        ],
    );

    $order = thirdAuditOrder('ORD-THD-001', [
        'network_touch_at' => CarbonImmutable::now()->addHour()->toIso8601String(),
    ], $customerId);

    event(new CommissionAttributionRequired($order));
    event(new CommissionAttributionRequired($order->fresh()));

    $metadata = $order->fresh()->metadata;

    expect(AffiliateConversion::query()->where('external_reference', 'ORD-THD-001')->count())->toBe(0)
        ->and($metadata['attribution_winner'] ?? null)->toBe('network')
        ->and($metadata['attribution_decision_reason'] ?? null)->toBe('network_last_touch');

    $touch = CarbonImmutable::parse((string) ($metadata['engine_touch_at'] ?? ''));
    $assignmentRecord = app(CustomerAssignmentReader::class)->activeFor('user', $customerId, null);

    expect($assignmentRecord?->id)->toBe($assignmentId)
        ->and($touch->equalTo($assignmentRecord->assignedAt->startOfSecond()))->toBeTrue();
});

test('assignment-only orders with an existing cart post through the assignment after arbitration', function (): void {
    $affiliate = thirdAuditAffiliate('THD007');
    $customerId = '33333333-3333-4333-8333-333333333333';

    app(CustomerAssignmentAdministration::class)->assign(
        (string) $affiliate->getKey(),
        null,
        'user',
        $customerId,
        [
            'consent' => ['given_at' => '2026-01-01T00:00:00Z', 'source' => 'checkout'],
            'expires_at' => CarbonImmutable::now()->addDay(),
        ],
    );

    $cart = app('cart')->getCurrentCart();

    $order = thirdAuditOrder('ORD-THD-002', [
        'cart_id' => $cart->getId(),
        'network_touch_at' => CarbonImmutable::now()->subHour()->toIso8601String(),
    ], $customerId);

    event(new CommissionAttributionRequired($order));
    event(new CommissionAttributionRequired($order->fresh()));

    $conversion = AffiliateConversion::query()->where('external_reference', 'ORD-THD-002')->first();

    expect($conversion)->not->toBeNull()
        ->and($conversion->affiliate_id)->toBe((string) $affiliate->getKey())
        ->and($order->fresh()->metadata['attribution_winner'] ?? null)->toBe('engine')
        ->and(AffiliateConversion::query()->where('external_reference', 'ORD-THD-002')->count())->toBe(1);
});

test('expired assignments do not post cartless orders', function (): void {
    $affiliate = thirdAuditAffiliate('THD008');
    $customerId = '44444444-4444-4444-8444-444444444444';

    app(CustomerAssignmentAdministration::class)->assign(
        (string) $affiliate->getKey(),
        null,
        'user',
        $customerId,
        [
            'consent' => ['given_at' => '2026-01-01T00:00:00Z', 'source' => 'checkout'],
            'expires_at' => CarbonImmutable::now()->subDay(),
        ],
    );

    $order = thirdAuditOrder('ORD-THD-003', [
        'network_touch_at' => CarbonImmutable::now()->subHour()->toIso8601String(),
    ], $customerId);

    event(new CommissionAttributionRequired($order));

    expect(AffiliateConversion::query()->where('external_reference', 'ORD-THD-003')->count())->toBe(0)
        ->and($order->fresh()->metadata['attribution_winner'] ?? null)->toBe('network');
});

test('catalog programs page with stable revision and terminal completeness', function (): void {
    foreach (['third-audit-page-a', 'third-audit-page-b', 'third-audit-page-c'] as $slug) {
        AffiliateProgram::create([
            'name' => 'Third Audit ' . $slug,
            'slug' => $slug,
            'status' => ProgramStatus::Active,
            'visibility' => ProgramVisibility::Public,
            'commission_type' => 'percentage',
            'default_commission_rate_basis_points' => 1000,
            'currency' => 'USD',
        ]);
    }

    $catalog = app(MerchantCatalog::class);

    $first = $catalog->availableProgramsPage(null, 2);

    expect($first['has_more'])->toBeTrue()
        ->and($first['complete'])->toBeFalse()
        ->and($first['next_cursor'])->not->toBeNull()
        ->and(count($first['data']))->toBe(2);

    $second = $catalog->availableProgramsPage($first['next_cursor'], 2);

    expect($second['has_more'])->toBeFalse()
        ->and($second['complete'])->toBeTrue()
        ->and($second['total'])->toBe($first['total'])
        ->and($second['revision'])->toBe($first['revision'])
        ->and(count($first['data']) + count($second['data']))->toBe($first['total']);

    $ids = array_merge(
        array_column($first['data'], 'program_id'),
        array_column($second['data'], 'program_id'),
    );

    expect($ids)->toBe(array_values(array_unique($ids)));
});

test('payout allocation evidence distinguishes allocated from verified paid and reversals', function (): void {
    $affiliate = thirdAuditAffiliate('THD009');

    $payout = AffiliatePayout::create([
        'reference' => 'THD-PAYOUT-1',
        'status' => PendingPayout::class,
        'total_minor' => 1000,
        'conversion_count' => 1,
        'currency' => 'USD',
        'payee_type' => $affiliate->getMorphClass(),
        'payee_id' => $affiliate->getKey(),
    ]);

    $conversion = AffiliateConversion::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'affiliate_payout_id' => (string) $payout->getKey(),
        'external_reference' => 'THD-SRC-1',
        'conversion_type' => 'purchase',
        'subtotal_minor' => 10000,
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::now()->subDay(),
    ]);

    $evidence = app(PayoutAllocationEvidence::class);

    expect($evidence->forConversion((string) $conversion->getKey())['state'])->toBe('allocated')
        ->and($evidence->forConversion((string) $conversion->getKey())['verified_paid_minor'])->toBe(0);

    $payout->forceFill([
        'status' => CompletedPayout::class,
        'paid_at' => CarbonImmutable::now()->subHour(),
        'settlement_confirmation_key' => 'THD-SETTLE-1',
        'settlement_evidence' => ['bank_ref' => 'BANK-1'],
    ])->save();
    $conversion->forceFill([
        'status' => PaidConversion::class,
        'paid_at' => CarbonImmutable::now()->subHour(),
    ])->save();

    $verified = $evidence->forSourceReference('THD-SRC-1');

    expect($verified)->toHaveCount(1)
        ->and($verified[0]['state'])->toBe('verified_paid')
        ->and($verified[0]['verified_paid_minor'])->toBe(1000)
        ->and($verified[0]['verified_paid_at'])->not->toBeNull()
        ->and($verified[0]['currency'])->toBe('USD');

    AffiliateConversion::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'parent_conversion_id' => (string) $conversion->getKey(),
        'external_reference' => 'THD-SRC-1',
        'conversion_type' => 'adjustment',
        'subtotal_minor' => -4000,
        'value_minor' => -4000,
        'commission_minor' => -400,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::now(),
    ]);

    $reversed = $evidence->forConversion((string) $conversion->getKey());

    expect($reversed['state'])->toBe('partially_reversed')
        ->and($reversed['reversed_minor'])->toBe(400)
        ->and($reversed['net_minor'])->toBe(600);
});

test('fixed policy default offsets volume tier bonus across the entire order and replays', function (): void {
    $program = thirdAuditProgram('third-audit-fixed-tier');
    $affiliate = thirdAuditAffiliate('THD-FIXED-TIER');
    AffiliateVolumeTier::create([
        'program_id' => $program->id,
        'name' => 'Ten percent',
        'min_volume_minor' => 0,
        'commission_rate_basis_points' => 1000,
        'currency' => 'USD',
        'period' => 'monthly',
    ]);
    $admin = app(ProgramPolicyAdministration::class);
    $version = $admin->createDraft($program->id, ['commission_type' => 'fixed', 'commission_value' => 1000]);
    $admin->activate($version, CarbonImmutable::now()->subDay());

    $conversion = thirdAuditRecordLines($affiliate, $program, 'THD-FIXED-TIER-1', [
        ['key' => 'first', 'sku' => 'A', 'quantity' => 1, 'unit_price_minor' => 100, 'discount_minor' => 0, 'tax_minor' => 0],
        ['key' => 'second', 'sku' => 'B', 'quantity' => 1, 'unit_price_minor' => 9900, 'discount_minor' => 0, 'tax_minor' => 0],
    ]);
    $replay = app(ConversionDecisionReader::class)->replay($conversion->id);

    expect($conversion->commission_minor)->toBe(1000)
        ->and((int) $conversion->lines->sum('commission_minor'))->toBe(1000)
        ->and($replay['hash_matches'])->toBeTrue()
        ->and($replay['commission_matches'])->toBeTrue();
});
