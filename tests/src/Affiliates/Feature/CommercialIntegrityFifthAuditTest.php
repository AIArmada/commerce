<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\FinancialRevenueRateProvider;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentReader;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Conversions\Actions\ApplyConversionAccounting;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationEvidence;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationQuery;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionDecisionReader;
use AIArmada\Affiliates\Features\Conversions\Api\PurchaseHistoryStatus;
use AIArmada\Affiliates\Features\Conversions\Api\RenewalEvidenceRecord;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBudgetCommitment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAllocationEvidence;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\States\CancelledPayout;
use AIArmada\Affiliates\Features\Payouts\States\PendingPayout;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function fifthAuditAffiliate(string $code): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => 'Fifth Audit ' . $code,
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function fifthAuditProgram(string $slug): AffiliateProgram
{
    return AffiliateProgram::create([
        'name' => 'Fifth Audit ' . $slug,
        'slug' => $slug . '-' . uniqid(),
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'requires_approval' => false,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'USD',
    ]);
}

function fifthAuditActivate(AffiliateProgram $program, array $terms, CarbonImmutable $effectiveFrom): string
{
    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), array_merge([
        'commission_type' => 'percentage',
        'commission_value' => 1000,
    ], $terms));
    $admin->activate($versionId, $effectiveFrom);

    return $versionId;
}

function fifthAuditMembership(Affiliate $affiliate, AffiliateProgram $program, string $status = 'approved'): AffiliateProgramMembership
{
    $now = CarbonImmutable::now();

    return AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => $status,
        'applied_at' => $now->subDays(2),
        'approved_at' => $status === MembershipStatus::Approved->value ? $now->subDay() : null,
    ]);
}

function fifthAuditConsent(?CarbonImmutable $at = null): array
{
    $at ??= CarbonImmutable::now();

    return [
        'given_at' => $at->subDays(2)->toIso8601String(),
        'source' => 'checkout',
    ];
}

function fifthAuditRecord(Affiliate $affiliate, ?AffiliateProgram $program, string $reference, array $payload = []): mixed
{
    $cart = app('cart')->getCurrentCart();
    $base = [
        'affiliate_id' => (string) $affiliate->getKey(),
        'external_reference' => $reference,
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
        'occurred_at' => CarbonImmutable::now(),
    ];

    if ($program !== null) {
        $base['affiliate_program_id'] = (string) $program->getKey();
    }

    return app(CartConversionRecording::class)->record($cart, array_merge($base, $payload));
}

function fifthAuditConversion(Affiliate $affiliate, string $reference, int $commission, string $status = ApprovedConversion::class, array $attributes = []): AffiliateConversion
{
    $conversion = new AffiliateConversion;
    $conversion->forceFill(array_merge([
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'external_reference' => $reference,
        'conversion_type' => 'purchase',
        'event_type' => 'purchase',
        'subtotal_minor' => 10000,
        'value_minor' => 10000,
        'commission_minor' => $commission,
        'commission_currency' => 'USD',
        'status' => $status,
        'occurred_at' => CarbonImmutable::now()->subHour(),
    ], $attributes));

    if (! $conversion->save()) {
        throw new RuntimeException('Fifth audit conversion creation was cancelled.');
    }

    if ($status !== RejectedConversion::class) {
        app(ApplyConversionAccounting::class)->handle($conversion);
    }

    return $conversion->fresh();
}

function fifthAuditPayout(Affiliate $affiliate, string $reference, int $total, int $count = 1): AffiliatePayout
{
    return AffiliatePayout::create([
        'reference' => $reference,
        'status' => PendingPayout::class,
        'total_minor' => $total,
        'conversion_count' => $count,
        'currency' => 'USD',
        'payee_type' => $affiliate->getMorphClass(),
        'payee_id' => (string) $affiliate->getKey(),
    ]);
}

test('native rule pricing classifies first repeat and renewal purchases from event and identity evidence', function (): void {
    $program = fifthAuditProgram('fifth-classify');
    $affiliate = fifthAuditAffiliate('FIFTH-CLS');

    AffiliateCommissionRule::create([
        'program_id' => (string) $program->getKey(),
        'name' => 'First purchase',
        'rule_type' => 'product',
        'priority' => 100,
        'conditions' => ['is_first_purchase' => true],
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'is_active' => true,
    ]);
    AffiliateCommissionRule::create([
        'program_id' => (string) $program->getKey(),
        'name' => 'Repeat purchase',
        'rule_type' => 'product',
        'priority' => 60,
        'conditions' => ['is_repeat_purchase' => true],
        'commission_type' => 'percentage',
        'commission_value' => 2500,
        'is_active' => true,
    ]);
    AffiliateCommissionRule::create([
        'program_id' => (string) $program->getKey(),
        'name' => 'Renewal',
        'rule_type' => 'product',
        'priority' => 80,
        'conditions' => ['is_renewal' => true, 'conversion_type' => 'renewal'],
        'commission_type' => 'percentage',
        'commission_value' => 3000,
        'is_active' => true,
    ]);

    app()->instance(ConversionClassificationReader::class, new class implements ConversionClassificationReader
    {
        public function resolve(ConversionClassificationQuery $query): ?ConversionClassificationEvidence
        {
            return match ($query->eventReference) {
                'FIFTH-CLS-1' => new ConversionClassificationEvidence('fifth-history', PurchaseHistoryStatus::First, evidenceReference: 'history:1'),
                'FIFTH-CLS-2' => new ConversionClassificationEvidence('fifth-history', PurchaseHistoryStatus::Repeat, evidenceReference: 'history:2'),
                'FIFTH-CLS-3' => new ConversionClassificationEvidence(
                    'fifth-history',
                    PurchaseHistoryStatus::Repeat,
                    new RenewalEvidenceRecord('FIFTH-CLS-1', 'sub-fifth', 'renewal:1'),
                    'history:3',
                ),
                default => new ConversionClassificationEvidence('fifth-history', PurchaseHistoryStatus::First, evidenceReference: 'history:4'),
            };
        }
    });

    $base = CarbonImmutable::parse('2026-06-01T10:00:00Z');
    $payload = ['customer_type' => 'user', 'customer_id' => 'fifth-cust', 'occurred_at' => $base];
    $first = fifthAuditRecord($affiliate, $program, 'FIFTH-CLS-1', $payload);
    $repeat = fifthAuditRecord($affiliate, $program, 'FIFTH-CLS-2', [
        ...$payload,
        'occurred_at' => $base->addMinute(),
    ]);
    $renewal = fifthAuditRecord($affiliate, $program, 'FIFTH-CLS-3', [
        ...$payload,
        'conversion_type' => 'renewal',
        'renewal_of' => 'FIFTH-CLS-1',
        'occurred_at' => $base->addMinutes(2),
    ]);
    $spoofed = fifthAuditRecord($affiliate, $program, 'FIFTH-CLS-4', [
        ...$payload,
        'customer_id' => 'fifth-cust-new',
        'conversion_type' => 'renewal',
        'renewal_of' => 'FIFTH-MISSING',
        'occurred_at' => $base->addMinutes(3),
    ]);

    expect($first?->commissionMinor)->toBe(2000)
        ->and($repeat?->commissionMinor)->toBe(2500)
        ->and($renewal?->commissionMinor)->toBe(3000)
        ->and($spoofed?->commissionMinor)->toBe(1000);

    $stored = AffiliateConversion::query()->findOrFail($first->id);
    $decision = app(ConversionDecisionReader::class)->decisionFor((string) $renewal->id);
    $spoofedDecision = app(ConversionDecisionReader::class)->decisionFor((string) $spoofed->id);

    expect($stored->customer_type)->toBe('user')
        ->and($stored->customer_id)->toBe('fifth-cust')
        ->and($decision->snapshot['pricing_context']['is_renewal'] ?? null)->toBeTrue()
        ->and($decision->snapshot['pricing_context']['is_first_purchase'] ?? null)->toBeFalse()
        ->and($decision->snapshot['renewal_of'] ?? null)->toBe('FIFTH-CLS-1')
        ->and($spoofedDecision->snapshot['pricing_context']['purchase_classification'] ?? null)->toBe('unknown')
        ->and($spoofedDecision->snapshot['pricing_context']['is_renewal'] ?? null)->toBeNull();
});

test('first purchase rule types only price genuine first purchases', function (): void {
    $program = fifthAuditProgram('fifth-typed-first');
    $affiliate = fifthAuditAffiliate('FIFTH-TYPED');

    AffiliateCommissionRule::create([
        'program_id' => (string) $program->getKey(),
        'name' => 'Typed first purchase',
        'rule_type' => 'first_purchase',
        'priority' => 10,
        'conditions' => [],
        'commission_type' => 'percentage',
        'commission_value' => 4000,
        'is_active' => true,
    ]);

    app()->instance(ConversionClassificationReader::class, new class implements ConversionClassificationReader
    {
        public function resolve(ConversionClassificationQuery $query): ?ConversionClassificationEvidence
        {
            return new ConversionClassificationEvidence(
                'fifth-history',
                $query->eventReference === 'FIFTH-TYPED-1' ? PurchaseHistoryStatus::First : PurchaseHistoryStatus::Repeat,
                evidenceReference: 'typed-history',
            );
        }
    });

    $first = fifthAuditRecord($affiliate, $program, 'FIFTH-TYPED-1', [
        'customer_type' => 'user',
        'customer_id' => 'fifth-typed-cust',
    ]);
    $repeat = fifthAuditRecord($affiliate, $program, 'FIFTH-TYPED-2', [
        'customer_type' => 'user',
        'customer_id' => 'fifth-typed-cust',
    ]);

    expect($first?->commissionMinor)->toBe(4000)
        ->and($repeat?->commissionMinor)->toBe(1000);
});

test('customer assignments are evaluated at event time including historical terminated and exhausted states', function (): void {
    $affiliate = fifthAuditAffiliate('FIFTH-HIST');
    $admin = app(CustomerAssignmentAdministration::class);
    $recording = app(CartConversionRecording::class);
    $cart = app('cart')->getCurrentCart();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-10T12:00:00Z'));

    try {
        $assignmentId = $admin->assign((string) $affiliate->getKey(), null, 'user', 'fifth-hist-cust', [
            'consent' => fifthAuditConsent(),
            'conversion_limit' => 2,
        ]);

        $beforeAssignment = $recording->record($cart, [
            'customer_type' => 'user',
            'customer_id' => 'fifth-hist-cust',
            'external_reference' => 'FIFTH-HIST-BEFORE',
            'conversion_type' => 'purchase',
            'subtotal' => 10000,
            'total' => 10000,
            'commission_currency' => 'USD',
            'occurred_at' => CarbonImmutable::parse('2026-06-10T11:00:00Z'),
        ]);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-10T14:00:00Z'));
        $admin->terminate($assignmentId, 'ops terminated');

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-10T15:00:00Z'));
        $delayed = $recording->record($cart, [
            'customer_type' => 'user',
            'customer_id' => 'fifth-hist-cust',
            'external_reference' => 'FIFTH-HIST-LATE',
            'conversion_type' => 'purchase',
            'subtotal' => 10000,
            'total' => 10000,
            'commission_currency' => 'USD',
            'occurred_at' => CarbonImmutable::parse('2026-06-10T13:00:00Z'),
        ]);

        expect($beforeAssignment)->toBeNull()
            ->and($delayed)->not->toBeNull();

        $conversion = AffiliateConversion::query()->findOrFail($delayed->id);

        expect($conversion->affiliate_id)->toBe((string) $affiliate->getKey())
            ->and($conversion->customer_assignment_id)->toBe($assignmentId);

        $secondDelayed = $recording->record($cart, [
            'customer_type' => 'user',
            'customer_id' => 'fifth-hist-cust',
            'external_reference' => 'FIFTH-HIST-LATE-2',
            'conversion_type' => 'purchase',
            'subtotal' => 10000,
            'total' => 10000,
            'commission_currency' => 'USD',
            'occurred_at' => CarbonImmutable::parse('2026-06-10T13:30:00Z'),
        ]);
        $exhaustedDelayed = $recording->record($cart, [
            'customer_type' => 'user',
            'customer_id' => 'fifth-hist-cust',
            'external_reference' => 'FIFTH-HIST-LATE-3',
            'conversion_type' => 'purchase',
            'subtotal' => 10000,
            'total' => 10000,
            'commission_currency' => 'USD',
            'occurred_at' => CarbonImmutable::parse('2026-06-10T13:45:00Z'),
        ]);

        expect($secondDelayed)->not->toBeNull()
            ->and($exhaustedDelayed)->toBeNull()
            ->and(AffiliateCustomerAssignment::query()->findOrFail($assignmentId)->conversions_used)->toBe(2);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('overlapping historical assignments resolve to the latest assignment deterministically', function (): void {
    $oldAffiliate = fifthAuditAffiliate('FIFTH-CONFLICT-OLD');
    $newAffiliate = fifthAuditAffiliate('FIFTH-CONFLICT-NEW');
    $admin = app(CustomerAssignmentAdministration::class);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-10T10:00:00Z'));

    try {
        $oldId = $admin->assign((string) $oldAffiliate->getKey(), null, 'user', 'fifth-conflict-cust', [
            'consent' => fifthAuditConsent(),
            'conversion_limit' => 2,
        ]);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-10T13:00:00Z'));
        $admin->terminate($oldId, 'scheduled replacement');

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-10T11:30:00Z'));
        $newId = $admin->assign((string) $newAffiliate->getKey(), null, 'user', 'fifth-conflict-cust', [
            'consent' => fifthAuditConsent(),
            'conversion_limit' => 2,
        ]);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-10T15:00:00Z'));
        $cart = app('cart')->getCurrentCart();
        $data = app(CartConversionRecording::class)->record($cart, [
            'customer_type' => 'user',
            'customer_id' => 'fifth-conflict-cust',
            'external_reference' => 'FIFTH-CONFLICT-1',
            'conversion_type' => 'purchase',
            'subtotal' => 10000,
            'total' => 10000,
            'commission_currency' => 'USD',
            'occurred_at' => CarbonImmutable::parse('2026-06-10T12:30:00Z'),
        ]);

        $conversion = AffiliateConversion::query()->findOrFail($data->id);

        expect($conversion->affiliate_id)->toBe((string) $newAffiliate->getKey())
            ->and($conversion->customer_assignment_id)->toBe($newId);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('assignment administration validates affiliate program membership and consent authority', function (): void {
    $affiliate = fifthAuditAffiliate('FIFTH-VALIDATE');
    $program = fifthAuditProgram('fifth-validate');
    $admin = app(CustomerAssignmentAdministration::class);

    expect(fn () => $admin->assign((string) Str::uuid(), null, 'user', 'fifth-val-1', ['consent' => fifthAuditConsent()]))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $admin->assign((string) $affiliate->getKey(), (string) $program->getKey(), 'user', 'fifth-val-2', ['consent' => fifthAuditConsent()]))
        ->toThrow(InvalidArgumentException::class);

    fifthAuditMembership($affiliate, $program);

    expect(fn () => $admin->assign((string) $affiliate->getKey(), (string) $program->getKey(), 'user', 'fifth-val-3', [
        'consent' => ['given_at' => CarbonImmutable::now()->addDay()->toIso8601String(), 'source' => 'checkout'],
    ]))->toThrow(InvalidArgumentException::class);

    expect(fn () => $admin->assign((string) $affiliate->getKey(), (string) $program->getKey(), 'user', 'fifth-val-4', [
        'consent' => ['given_at' => CarbonImmutable::now()->subDay()->toIso8601String(), 'source' => ''],
    ]))->toThrow(InvalidArgumentException::class);

    $id = $admin->assign((string) $affiliate->getKey(), (string) $program->getKey(), 'user', 'fifth-val-5', [
        'consent' => fifthAuditConsent(),
    ]);

    expect($id)->not->toBeEmpty();

    AffiliateCustomerAssignment::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => null,
        'customer_type' => 'user',
        'customer_id' => 'fifth-val-forged',
        'status' => 'active',
        'assigned_at' => CarbonImmutable::now()->subMinute(),
        'conversions_used' => 0,
        'consent' => null,
    ]);

    expect(app(CustomerAssignmentReader::class)->activeFor('user', 'fifth-val-forged', null))->toBeNull();

    $cart = app('cart')->getCurrentCart();
    $forgedRecording = app(CartConversionRecording::class)->record($cart, [
        'customer_type' => 'user',
        'customer_id' => 'fifth-val-forged',
        'external_reference' => 'FIFTH-FORGED-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
    ]);

    expect($forgedRecording)->toBeNull();
});

test('assignment validation rejects cross-owner affiliate and program references', function (): void {
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    [$affiliateA, $programA] = OwnerContext::withOwner($ownerA, function (): array {
        $affiliate = fifthAuditAffiliate('FIFTH-OWN-A');
        $program = fifthAuditProgram('fifth-owner-a');
        fifthAuditMembership($affiliate, $program);

        return [$affiliate, $program];
    });
    [$affiliateB, $programB] = OwnerContext::withOwner($ownerB, function (): array {
        $affiliate = fifthAuditAffiliate('FIFTH-OWN-B');
        $program = fifthAuditProgram('fifth-owner-b');
        fifthAuditMembership($affiliate, $program);

        return [$affiliate, $program];
    });

    OwnerContext::withOwner($ownerA, function () use ($affiliateA, $affiliateB, $programA, $programB): void {
        $admin = app(CustomerAssignmentAdministration::class);

        expect(fn () => $admin->assign((string) $affiliateB->getKey(), null, 'user', 'fifth-cross-1', ['consent' => fifthAuditConsent()]))
            ->toThrow(InvalidArgumentException::class);
        expect(fn () => $admin->assign((string) $affiliateA->getKey(), (string) $programB->getKey(), 'user', 'fifth-cross-2', ['consent' => fifthAuditConsent()]))
            ->toThrow(InvalidArgumentException::class);

        $id = $admin->assign((string) $affiliateA->getKey(), (string) $programA->getKey(), 'user', 'fifth-cross-3', ['consent' => fifthAuditConsent()]);

        expect($id)->not->toBeEmpty();
    });
});

test('order listener never records an engine winner when the recorder declines posting', function (): void {
    $affiliate = fifthAuditAffiliate('FIFTH-LISTENER');
    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart);
    $cart->add('fifth-listener-item', 'Fifth audit item', 10.00, 1);
    $attribution = AffiliateAttribution::query()->where('affiliate_id', (string) $affiliate->getKey())->firstOrFail();

    DB::table((new AffiliateAttribution)->getTable())->where('id', $attribution->getKey())->update([
        'affiliate_id' => (string) Str::uuid(),
        'last_referred_at' => CarbonImmutable::now(),
    ]);

    $order = Order::factory()->paid()->create([
        'order_number' => 'FIFTH-LISTENER-1',
        'discount_total' => 0,
        'shipping_total' => 0,
        'tax_total' => 0,
        'subtotal' => 10000,
        'grand_total' => 10000,
        'currency' => 'USD',
        'metadata' => [
            'cart_id' => $cart->getId(),
            'network_touch_at' => CarbonImmutable::now()->subHour()->toIso8601String(),
        ],
    ]);

    event(new CommissionAttributionRequired($order));

    $metadata = $order->fresh()->metadata;

    expect(AffiliateConversion::query()->where('external_reference', 'FIFTH-LISTENER-1')->count())->toBe(0)
        ->and($metadata['attribution_winner'] ?? null)->toBe('network')
        ->and(array_key_exists('engine_touch_at', $metadata))->toBeTrue()
        ->and($metadata['engine_touch_at'])->toBeNull();
});

test('budget commitments convert into the agreed budget currency using an authoritative rate', function (): void {
    $program = fifthAuditProgram('fifth-fx-budget');
    fifthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 2000,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = fifthAuditAffiliate('FIFTH-FX-CURRENCY');

    $provider = new class implements FinancialRevenueRateProvider
    {
        public function rate(string $from, string $to, DateTimeInterface $asOf, ?RecordReference $owner): ?string
        {
            return $from === 'EUR' && $to === 'USD' ? '1.25' : null;
        }
    };
    app()->instance(FinancialRevenueRateProvider::class, $provider);

    try {
        $at = CarbonImmutable::parse('2026-06-05T10:00:00Z');
        $first = fifthAuditRecord($affiliate, $program, 'FIFTH-FX-1', [
            'commission_currency' => 'EUR',
            'occurred_at' => $at,
        ]);
        $second = fifthAuditRecord($affiliate, $program, 'FIFTH-FX-2', [
            'commission_currency' => 'EUR',
            'occurred_at' => $at->addHour(),
        ]);

        $firstConversion = AffiliateConversion::query()->findOrFail($first->id);
        $secondConversion = AffiliateConversion::query()->findOrFail($second->id);
        $commitment = AffiliateBudgetCommitment::query()
            ->where('scope_type', 'program')
            ->where('program_id', (string) $program->getKey())
            ->sole();

        expect($firstConversion->commission_minor)->toBe(1000)
            ->and($firstConversion->commission_currency)->toBe('EUR')
            ->and($firstConversion->budget_committed_minor)->toBe(1250)
            ->and($commitment->currency)->toBe('USD')
            ->and($commitment->ceiling_minor)->toBe(2000)
            ->and($commitment->committed_minor)->toBe(1250)
            ->and($commitment->committed_count)->toBe(1)
            ->and($secondConversion->budget_committed_minor)->toBe(0)
            ->and($secondConversion->metadata['budget_exhausted'] ?? false)->toBeTrue()
            ->and($secondConversion->metadata['budget_currency'] ?? null)->toBe('USD')
            ->and($secondConversion->metadata['budget_requested_minor'] ?? null)->toBe(1250)
            ->and($secondConversion->metadata['budget_shortfall_minor'] ?? null)->toBe(1250);
    } finally {
        app()->forgetInstance(FinancialRevenueRateProvider::class);
    }
});

test('budget commitments fail closed when the agreed currency cannot be converted', function (): void {
    $program = fifthAuditProgram('fifth-fx-missing');
    fifthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 2000,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = fifthAuditAffiliate('FIFTH-FX-MISSING');

    expect(fn () => fifthAuditRecord($affiliate, $program, 'FIFTH-FX-MISSING-1', [
        'commission_currency' => 'EUR',
        'occurred_at' => CarbonImmutable::parse('2026-06-05T10:00:00Z'),
    ]))->toThrow(FinancialValuationUnavailable::class);

    expect(AffiliateConversion::query()->where('external_reference', 'FIFTH-FX-MISSING-1')->count())->toBe(0);
});

test('count-only zero-commission events consume and release count budgets', function (): void {
    $program = fifthAuditProgram('fifth-count-only');
    fifthAuditActivate($program, [
        'commission_value' => 0,
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_count' => 1,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = fifthAuditAffiliate('FIFTH-COUNT');

    $first = fifthAuditRecord($affiliate, $program, 'FIFTH-COUNT-1');
    $firstConversion = AffiliateConversion::query()->findOrFail($first->id);
    $commitment = AffiliateBudgetCommitment::query()
        ->where('scope_type', 'program')
        ->where('program_id', (string) $program->getKey())
        ->sole();

    expect($firstConversion->commission_minor)->toBe(0)
        ->and($firstConversion->budget_committed_minor)->toBe(0)
        ->and($firstConversion->budget_committed_count)->toBe(1)
        ->and($commitment->committed_minor)->toBe(0)
        ->and($commitment->committed_count)->toBe(1)
        ->and($commitment->count_ceiling)->toBe(1);

    $second = fifthAuditRecord($affiliate, $program, 'FIFTH-COUNT-2');
    $secondConversion = AffiliateConversion::query()->findOrFail($second->id);

    expect($secondConversion->budget_committed_count)->toBe(0)
        ->and($secondConversion->metadata['budget_exhausted'] ?? false)->toBeTrue()
        ->and($commitment->fresh()->committed_count)->toBe(1);

    app(ConversionAdministration::class)->transition((string) $firstConversion->getKey(), 'rejected');

    expect($commitment->fresh()->committed_count)->toBe(0)
        ->and($firstConversion->fresh()->budget_committed_count)->toBe(0);

    $third = fifthAuditRecord($affiliate, $program, 'FIFTH-COUNT-3');
    $thirdConversion = AffiliateConversion::query()->findOrFail($third->id);

    expect($thirdConversion->budget_committed_count)->toBe(1)
        ->and($commitment->fresh()->committed_count)->toBe(1);
});

test('versioned budget caps ignore delayed old versions and clear removed ceilings', function (): void {
    $program = fifthAuditProgram('fifth-versioned-caps');
    $v1 = fifthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'lifetime',
            'program_minor' => 1000,
            'program_count' => 10,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $v2 = fifthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'lifetime',
            'program_minor' => 5000,
            'program_count' => 20,
        ],
    ], CarbonImmutable::parse('2026-07-01T00:00:00Z'));
    $v3 = fifthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'lifetime',
            'program_minor' => null,
            'program_count' => null,
        ],
    ], CarbonImmutable::parse('2026-10-01T00:00:00Z'));
    $affiliate = fifthAuditAffiliate('FIFTH-VERSIONED');

    fifthAuditRecord($affiliate, $program, 'FIFTH-VER-V2', [
        'occurred_at' => CarbonImmutable::parse('2026-09-01T00:00:00Z'),
    ]);
    $commitment = AffiliateBudgetCommitment::query()
        ->where('scope_type', 'program')
        ->where('program_id', (string) $program->getKey())
        ->sole();

    expect($commitment->ceiling_minor)->toBe(5000)
        ->and($commitment->count_ceiling)->toBe(20)
        ->and($commitment->policy_version_id)->toBe($v2)
        ->and($commitment->committed_minor)->toBe(1000);

    fifthAuditRecord($affiliate, $program, 'FIFTH-VER-V1-DELAYED', [
        'occurred_at' => CarbonImmutable::parse('2026-03-01T00:00:00Z'),
    ]);
    $commitment->refresh();

    expect($commitment->ceiling_minor)->toBe(5000)
        ->and($commitment->count_ceiling)->toBe(20)
        ->and($commitment->policy_version_id)->toBe($v2)
        ->and($commitment->committed_minor)->toBe(2000)
        ->and($commitment->committed_count)->toBe(2);

    fifthAuditRecord($affiliate, $program, 'FIFTH-VER-V3', [
        'occurred_at' => CarbonImmutable::parse('2026-11-01T00:00:00Z'),
    ]);
    $commitment->refresh();

    expect($commitment->ceiling_minor)->toBeNull()
        ->and($commitment->count_ceiling)->toBeNull()
        ->and($commitment->policy_version_id)->toBe($v3)
        ->and($commitment->committed_minor)->toBe(3000)
        ->and($commitment->committed_count)->toBe(3);

    fifthAuditRecord($affiliate, $program, 'FIFTH-VER-V2-DELAYED', [
        'occurred_at' => CarbonImmutable::parse('2026-08-01T00:00:00Z'),
    ]);
    $commitment->refresh();

    expect($commitment->ceiling_minor)->toBeNull()
        ->and($commitment->count_ceiling)->toBeNull()
        ->and($commitment->policy_version_id)->toBe($v3)
        ->and($commitment->committed_minor)->toBe(4000)
        ->and($commitment->committed_count)->toBe(4);

    expect($v1)->not->toBe($v2)->and($v2)->not->toBe($v3);
});

test('payout evidence enforces the conversion event cutoff and isolates global rows from tenant allocations', function (): void {
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $occurredAt = CarbonImmutable::now()->subHour();

    [$affiliateA, $payout, $tenantConversion] = OwnerContext::withOwner($ownerA, function () use ($occurredAt): array {
        $affiliate = fifthAuditAffiliate('FIFTH-OWNER-A');
        $payout = fifthAuditPayout($affiliate, 'FIFTH-OWNER-PAYOUT', 1000, 2);
        $conversion = fifthAuditConversion($affiliate, 'FIFTH-OWNER-REF', 1000, ApprovedConversion::class, [
            'affiliate_payout_id' => (string) $payout->getKey(),
            'occurred_at' => $occurredAt,
        ]);

        return [$affiliate, $payout, $conversion];
    });
    OwnerContext::withOwner($ownerB, fn () => fifthAuditAffiliate('FIFTH-OTHER-B'));

    $globalConversion = OwnerContext::withOwner(null, function () use ($affiliateA, $occurredAt): AffiliateConversion {
        $conversion = new AffiliateConversion;
        $conversion->forceFill([
            'affiliate_id' => (string) $affiliateA->getKey(),
            'affiliate_code' => $affiliateA->code,
            'external_reference' => 'FIFTH-OWNER-REF',
            'conversion_type' => 'purchase',
            'event_type' => 'purchase',
            'subtotal_minor' => 0,
            'value_minor' => 0,
            'commission_minor' => 0,
            'commission_currency' => 'USD',
            'status' => ApprovedConversion::class,
            'occurred_at' => $occurredAt,
            'owner_type' => null,
            'owner_id' => null,
        ])->save();

        return $conversion->fresh();
    });

    DB::table((new AffiliateConversion)->getTable())->where('id', $globalConversion->getKey())->update([
        'affiliate_payout_id' => (string) $payout->getKey(),
        'owner_type' => null,
        'owner_id' => null,
    ]);

    $evidence = app(PayoutAllocationEvidence::class);
    $auditAt = CarbonImmutable::now()->addSecond();
    $beforeOccurrence = OwnerContext::withOwner($ownerA, fn (): ?array => $evidence->forConversion((string) $tenantConversion->getKey(), $occurredAt->subSecond()));
    $current = OwnerContext::withOwner($ownerA, fn (): ?array => $evidence->forConversion((string) $tenantConversion->getKey(), $auditAt));

    expect($beforeOccurrence)->toBeNull()
        ->and($current)->not->toBeNull()
        ->and($current['allocation_valid'])->toBeFalse()
        ->and($current['allocated_minor'])->toBe(0)
        ->and($current['state'])->toBe('unallocated')
        ->and($current['verified_paid_minor'])->toBe(0);
});

test('historical payout evidence does not claim cancellations or rejections before they occurred', function (): void {
    $now = CarbonImmutable::now();
    $affiliate = fifthAuditAffiliate('FIFTH-HISTORY-EVIDENCE');
    $payout = fifthAuditPayout($affiliate, 'FIFTH-HISTORY-PAYOUT', 1000, 1);

    DB::table((new AffiliatePayout)->getTable())->where('id', $payout->getKey())->update([
        'created_at' => $now->subDay(),
        'updated_at' => $now->subDay(),
    ]);

    $conversion = fifthAuditConversion($affiliate, 'FIFTH-HISTORY-REF', 1000, ApprovedConversion::class, [
        'affiliate_payout_id' => (string) $payout->getKey(),
        'occurred_at' => $now->subDay(),
    ]);
    $payout->forceFill([
        'status' => CancelledPayout::class,
        'cancelled_at' => $now->addHour(),
    ])->save();

    $evidence = app(PayoutAllocationEvidence::class);
    $beforeCancel = $evidence->forConversion((string) $conversion->getKey(), $now);
    $afterCancel = $evidence->forConversion((string) $conversion->getKey(), $now->addHours(2));

    expect($beforeCancel['state'])->toBe('allocated')
        ->and($beforeCancel['allocated_minor'])->toBe(1000)
        ->and($afterCancel['state'])->toBe('unallocated')
        ->and($afterCancel['allocated_minor'])->toBe(0);

    $rejectedAffiliate = fifthAuditAffiliate('FIFTH-HISTORY-REJECT');
    $rejected = fifthAuditConversion($rejectedAffiliate, 'FIFTH-HISTORY-REJECT-REF', 1000, RejectedConversion::class, [
        'occurred_at' => $now->subDay(),
        'rejected_at' => $now->addHour(),
    ]);
    $beforeReject = $evidence->forConversion((string) $rejected->getKey(), $now);
    $afterReject = $evidence->forConversion((string) $rejected->getKey(), $now->addHours(2));

    expect($beforeReject['state'])->toBe('unallocated')
        ->and($afterReject['state'])->toBe('rejected');
});
