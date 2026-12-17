<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\FinancialRevenueRateProvider;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Conversions\Api\AuthoritativeConversionSource;
use AIArmada\Affiliates\Features\Conversions\Api\BudgetCommitmentGuard;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationEvidence;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationQuery;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionDecisionReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReconciliation;
use AIArmada\Affiliates\Features\Conversions\Api\OrderLineRefundReversal;
use AIArmada\Affiliates\Features\Conversions\Api\PurchaseHistoryStatus;
use AIArmada\Affiliates\Features\Conversions\Api\RenewalEvidenceRecord;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBudgetCommitment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateReconciliationDiscrepancy;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\Support\ConversionCustomerLock;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function sixthAuditAffiliate(string $code): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => 'Sixth Audit ' . $code,
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function sixthAuditProgram(string $slug): AffiliateProgram
{
    return AffiliateProgram::create([
        'name' => 'Sixth Audit ' . $slug,
        'slug' => $slug . '-' . uniqid(),
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'requires_approval' => false,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'USD',
    ]);
}

function sixthAuditActivate(AffiliateProgram $program, array $terms, CarbonImmutable $effectiveFrom): string
{
    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), array_merge([
        'commission_type' => 'percentage',
        'commission_value' => 1000,
    ], $terms));
    $admin->activate($versionId, $effectiveFrom);

    return $versionId;
}

function sixthAuditMembership(Affiliate $affiliate, AffiliateProgram $program): void
{
    $now = CarbonImmutable::now();

    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => $now->subDays(2),
        'approved_at' => $now->subDay(),
    ]);
}

function sixthAuditAssign(Affiliate $affiliate, ?AffiliateProgram $program, string $customerId): string
{
    return app(CustomerAssignmentAdministration::class)->assign(
        (string) $affiliate->getKey(),
        $program?->getKey(),
        'user',
        $customerId,
        [
            'consent' => [
                'given_at' => CarbonImmutable::now()->subDays(5)->toIso8601String(),
                'source' => 'checkout',
            ],
            'conversion_limit' => 20,
        ],
    );
}

function sixthAuditOrder(string $number, string $customerId, array $attributes = [], array $items = []): Order
{
    $subtotal = $items === []
        ? (int) ($attributes['subtotal'] ?? 10000)
        : array_sum(array_map(
            static fn (array $item): int => (int) ($item['unit_price'] ?? 10000) * (int) ($item['quantity'] ?? 1),
            $items,
        ));

    $order = Order::factory()->paid()->create(array_merge([
        'order_number' => $number,
        'customer_type' => 'user',
        'customer_id' => $customerId,
        'currency' => 'USD',
        'metadata' => [],
        'subtotal' => $subtotal,
        'discount_total' => 0,
        'shipping_total' => 0,
        'tax_total' => 0,
        'grand_total' => $subtotal,
    ], $attributes));

    foreach ($items as $item) {
        OrderItem::create(array_merge([
            'order_id' => $order->getKey(),
            'name' => 'Sixth audit item',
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

function sixthAuditRecord(Affiliate $affiliate, AffiliateProgram $program, string $reference, array $payload = []): mixed
{
    $cart = app('cart')->getCurrentCart();

    return app(CartConversionRecording::class)->record($cart, array_merge([
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => $reference,
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
        'occurred_at' => CarbonImmutable::now(),
    ], $payload));
}

function sixthAuditCommitment(AffiliateProgram $program): AffiliateBudgetCommitment
{
    return AffiliateBudgetCommitment::query()
        ->where('scope_type', 'program')
        ->where('program_id', (string) $program->getKey())
        ->sole();
}

function sixthAuditBindSource(array $rows): void
{
    app()->instance(AuthoritativeConversionSource::class, new class($rows) implements AuthoritativeConversionSource
    {
        public function __construct(private array $rows) {}

        public function expectedSales(): iterable
        {
            return $this->rows;
        }
    });
}

test('native orders derive purchase classification from paid order history and verify renewals', function (): void {
    $program = sixthAuditProgram('sixth-history');
    $affiliate = sixthAuditAffiliate('SIX-HIST');
    sixthAuditMembership($affiliate, $program);
    sixthAuditAssign($affiliate, $program, '11111111-1111-4111-8111-111111111111');

    foreach ([
        ['First purchase', 'product', 100, ['is_first_purchase' => true], 2000],
        ['Repeat purchase', 'recurring', 60, [], 2500],
        ['Renewal', 'product', 80, ['is_renewal' => true, 'conversion_type' => 'renewal'], 3000],
    ] as [$name, $type, $priority, $conditions, $commission]) {
        AffiliateCommissionRule::create([
            'program_id' => (string) $program->getKey(),
            'name' => $name,
            'rule_type' => $type,
            'priority' => $priority,
            'conditions' => $conditions,
            'commission_type' => 'percentage',
            'commission_value' => $commission,
            'is_active' => true,
        ]);
    }

    $readerState = new stdClass;
    $readerState->events = [];
    app()->instance(ConversionClassificationReader::class, new class($readerState) implements ConversionClassificationReader
    {
        public function __construct(private object $state) {}

        public function resolve(ConversionClassificationQuery $query): ?ConversionClassificationEvidence
        {
            $this->state->events[] = $query->eventReference;

            if ($query->eventReference !== 'ORD-SIX-REN-1'
                || $query->claimedRenewalOf !== 'ORD-SIX-HIST-1'
                || $query->claimedSubscriptionReference !== 'sub-sixth') {
                return null;
            }

            return new ConversionClassificationEvidence(
                'sixth-renewal-source',
                PurchaseHistoryStatus::Repeat,
                new RenewalEvidenceRecord('ORD-SIX-HIST-1', 'sub-sixth', 'attested:ORD-SIX-REN-1'),
                'renewal-evidence:ORD-SIX-REN-1',
            );
        }
    });

    $base = CarbonImmutable::now()->addMinute();
    $programMetadata = ['affiliate_program_id' => (string) $program->getKey()];

    sixthAuditOrder('ORD-SIX-HIST-0', '11111111-1111-4111-8111-111111111111', [
        'paid_at' => $base,
        'metadata' => $programMetadata,
    ]);

    $current = sixthAuditOrder('ORD-SIX-HIST-1', '11111111-1111-4111-8111-111111111111', [
        'paid_at' => $base->addHour(),
        'metadata' => $programMetadata,
    ]);

    event(new CommissionAttributionRequired($current));

    $repeat = AffiliateConversion::query()->where('external_reference', 'ORD-SIX-HIST-1')->sole();
    $decision = app(ConversionDecisionReader::class)->decisionFor((string) $repeat->getKey());

    expect($repeat->commission_minor)->toBe(2500)
        ->and($decision->snapshot['pricing_context']['purchase_classification'] ?? null)->toBe('repeat')
        ->and($decision->snapshot['pricing_context']['is_first_purchase'] ?? null)->toBeFalse()
        ->and($decision->snapshot['pricing_context']['is_repeat_purchase'] ?? null)->toBeTrue()
        ->and($decision->snapshot['pricing_context']['classification_source'] ?? null)->toBe('orders');

    $leadConversion = new AffiliateConversion;
    $leadConversion->forceFill([
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => 'ORD-SIX-LEAD-CONVERSION',
        'conversion_type' => 'lead',
        'event_type' => 'lead',
        'customer_type' => 'user',
        'customer_id' => '22222222-2222-4222-8222-222222222222',
        'subtotal_minor' => 0,
        'value_minor' => 0,
        'commission_minor' => 0,
        'commission_currency' => 'USD',
        'status' => PendingConversion::class,
        'occurred_at' => $base->subDays(2),
    ])->save();
    sixthAuditAssign($affiliate, $program, '22222222-2222-4222-8222-222222222222');

    $leadCustomerOrder = sixthAuditOrder('ORD-SIX-LEAD-1', '22222222-2222-4222-8222-222222222222', [
        'paid_at' => $base->addHours(2),
        'metadata' => $programMetadata,
    ]);
    event(new CommissionAttributionRequired($leadCustomerOrder));

    $first = AffiliateConversion::query()->where('external_reference', 'ORD-SIX-LEAD-1')->sole();
    $firstDecision = app(ConversionDecisionReader::class)->decisionFor((string) $first->getKey());

    expect($first->commission_minor)->toBe(2000)
        ->and($firstDecision->snapshot['pricing_context']['purchase_classification'] ?? null)->toBe('first');

    $renewalOrder = sixthAuditOrder('ORD-SIX-REN-1', '11111111-1111-4111-8111-111111111111', [
        'paid_at' => $base->addHours(3),
        'metadata' => [
            ...$programMetadata,
            'renewal_of' => 'ORD-SIX-HIST-1',
            'subscription_reference' => 'sub-sixth',
        ],
    ]);
    event(new CommissionAttributionRequired($renewalOrder));

    $renewal = AffiliateConversion::query()->where('external_reference', 'ORD-SIX-REN-1')->sole();
    $renewalDecision = app(ConversionDecisionReader::class)->decisionFor((string) $renewal->getKey());

    expect($renewal->commission_minor)->toBe(3000)
        ->and($renewalDecision->snapshot['pricing_context']['is_renewal'] ?? null)->toBeTrue()
        ->and($renewalDecision->snapshot['pricing_context']['renewal_of'] ?? null)->toBe('ORD-SIX-HIST-1')
        ->and($renewalDecision->snapshot['pricing_context']['renewal_subscription_reference'] ?? null)->toBe('sub-sixth')
        ->and($renewalDecision->snapshot['pricing_context']['renewal_evidence_source'] ?? null)->toBe('sixth-renewal-source')
        ->and($renewalDecision->snapshot['renewal_of'] ?? null)->toBe('ORD-SIX-HIST-1');

    $unrelatedSameCustomerOrder = sixthAuditOrder('ORD-SIX-REN-UNRELATED', '11111111-1111-4111-8111-111111111111', [
        'paid_at' => $base->addHours(3)->addMinutes(30),
        'metadata' => [
            ...$programMetadata,
            'renewal_of' => 'ORD-SIX-HIST-0',
        ],
    ]);
    event(new CommissionAttributionRequired($unrelatedSameCustomerOrder));

    $unrelated = AffiliateConversion::query()->where('external_reference', 'ORD-SIX-REN-UNRELATED')->sole();
    $unrelatedDecision = app(ConversionDecisionReader::class)->decisionFor((string) $unrelated->getKey());

    expect($unrelated->commission_minor)->toBe(1000)
        ->and($unrelatedDecision->snapshot['pricing_context']['purchase_classification'] ?? null)->toBe('unknown')
        ->and($unrelatedDecision->snapshot['pricing_context']['is_renewal'] ?? null)->toBeNull()
        ->and($unrelatedDecision->snapshot['pricing_context']['is_first_purchase'] ?? null)->toBeNull()
        ->and($unrelatedDecision->snapshot['renewal_of'] ?? null)->toBeNull()
        ->and($readerState->events)->toContain('ORD-SIX-REN-1', 'ORD-SIX-REN-UNRELATED');

    $forgedOrder = sixthAuditOrder('ORD-SIX-REN-FORGED', '11111111-1111-4111-8111-111111111111', [
        'paid_at' => $base->addHours(4),
        'metadata' => [
            ...$programMetadata,
            'renewal_of' => 'ORD-SIX-MISSING',
        ],
    ]);
    event(new CommissionAttributionRequired($forgedOrder));

    $forged = AffiliateConversion::query()->where('external_reference', 'ORD-SIX-REN-FORGED')->sole();
    $forgedDecision = app(ConversionDecisionReader::class)->decisionFor((string) $forged->getKey());

    expect($forged->commission_minor)->toBe(1000)
        ->and($forgedDecision->snapshot['pricing_context']['purchase_classification'] ?? null)->toBe('unknown')
        ->and($forgedDecision->snapshot['pricing_context']['is_renewal'] ?? null)->toBeNull()
        ->and($forgedDecision->snapshot['pricing_context']['is_first_purchase'] ?? null)->toBeNull()
        ->and($forgedDecision->snapshot['renewal_of'] ?? null)->toBeNull();

    sixthAuditAssign($affiliate, $program, '33333333-3333-4333-8333-333333333333');
    sixthAuditOrder('ORD-SIX-OTHER-0', '33333333-3333-4333-8333-333333333333', [
        'paid_at' => $base->subHour(),
        'metadata' => $programMetadata,
    ]);
    $crossCustomerForgery = sixthAuditOrder('ORD-SIX-REN-CROSS', '11111111-1111-4111-8111-111111111111', [
        'paid_at' => $base->addHours(5),
        'metadata' => [
            ...$programMetadata,
            'renewal_of' => 'ORD-SIX-OTHER-0',
        ],
    ]);
    event(new CommissionAttributionRequired($crossCustomerForgery));

    $crossForged = AffiliateConversion::query()->where('external_reference', 'ORD-SIX-REN-CROSS')->sole();
    $crossDecision = app(ConversionDecisionReader::class)->decisionFor((string) $crossForged->getKey());

    expect($crossForged->commission_minor)->toBe(1000)
        ->and($crossDecision->snapshot['pricing_context']['purchase_classification'] ?? null)->toBe('unknown')
        ->and($crossDecision->snapshot['pricing_context']['is_renewal'] ?? null)->toBeNull();

    event(new CommissionAttributionRequired($current->fresh()));

    expect(AffiliateConversion::query()->where('external_reference', 'ORD-SIX-HIST-1')->count())->toBe(1)
        ->and(AffiliateConversion::query()->where('external_reference', 'ORD-SIX-HIST-1')->sole()->commission_minor)->toBe(2500);
});

test('generic conversion sources fail closed without authoritative classification evidence', function (): void {
    $program = sixthAuditProgram('sixth-generic');
    $affiliate = sixthAuditAffiliate('SIX-GEN');

    foreach ([
        ['First purchase', 100, ['is_first_purchase' => true], 2000],
        ['Recurring', 80, ['is_recurring' => true], 3000],
    ] as [$name, $priority, $conditions, $commission]) {
        AffiliateCommissionRule::create([
            'program_id' => (string) $program->getKey(),
            'name' => $name,
            'rule_type' => 'product',
            'priority' => $priority,
            'conditions' => $conditions,
            'commission_type' => 'percentage',
            'commission_value' => $commission,
            'is_active' => true,
        ]);
    }

    $base = CarbonImmutable::parse('2026-06-02T10:00:00Z');
    $customer = ['customer_type' => 'user', 'customer_id' => 'sixth-generic-cust'];
    $first = sixthAuditRecord($affiliate, $program, 'SIX-GEN-1', [...$customer, 'occurred_at' => $base]);
    $second = sixthAuditRecord($affiliate, $program, 'SIX-GEN-2', [...$customer, 'occurred_at' => $base->addHour()]);
    $renewal = sixthAuditRecord($affiliate, $program, 'SIX-GEN-3', [
        ...$customer,
        'conversion_type' => 'renewal',
        'renewal_of' => 'SIX-GEN-1',
        'occurred_at' => $base->addHours(2),
    ]);

    foreach ([$first, $second, $renewal] as $recorded) {
        $conversion = AffiliateConversion::query()->findOrFail($recorded->id);
        $decision = app(ConversionDecisionReader::class)->decisionFor((string) $conversion->getKey());
        $context = $decision->snapshot['pricing_context'] ?? [];

        expect($conversion->commission_minor)->toBe(1000)
            ->and($context['purchase_classification'] ?? null)->toBe('unknown')
            ->and($context)->toHaveKey('is_first_purchase')
            ->and($context['is_first_purchase'])->toBeNull()
            ->and($context)->toHaveKey('is_repeat_purchase')
            ->and($context['is_repeat_purchase'])->toBeNull()
            ->and($context)->toHaveKey('is_renewal')
            ->and($context['is_renewal'])->toBeNull()
            ->and($context)->toHaveKey('is_recurring')
            ->and($context['is_recurring'])->toBeNull();
    }
});

test('bound classification evidence resolves purchases once and same-event replay stays stable', function (): void {
    $program = sixthAuditProgram('sixth-bound');
    $affiliate = sixthAuditAffiliate('SIX-BOUND');

    foreach ([
        ['First purchase', 100, ['is_first_purchase' => true], 2000],
        ['Repeat purchase', 60, ['is_repeat_purchase' => true], 2500],
        ['Renewal', 80, ['is_renewal' => true, 'conversion_type' => 'renewal'], 3000],
    ] as [$name, $priority, $conditions, $commission]) {
        AffiliateCommissionRule::create([
            'program_id' => (string) $program->getKey(),
            'name' => $name,
            'rule_type' => 'product',
            'priority' => $priority,
            'conditions' => $conditions,
            'commission_type' => 'percentage',
            'commission_value' => $commission,
            'is_active' => true,
        ]);
    }

    $state = new stdClass;
    $state->calls = 0;
    app()->instance(ConversionClassificationReader::class, new class($state) implements ConversionClassificationReader
    {
        public function __construct(private object $state) {}

        public function resolve(ConversionClassificationQuery $query): ?ConversionClassificationEvidence
        {
            $this->state->calls++;

            if (in_array($query->eventReference, ['SIX-BOUND-REN-1', 'SIX-BOUND-REN-2'], true)) {
                return new ConversionClassificationEvidence(
                    'sixth-bound-source',
                    PurchaseHistoryStatus::Repeat,
                    new RenewalEvidenceRecord('SIX-BOUND-1', 'sub-bound', 'renewal:bound'),
                    'sixth-evidence:' . $query->eventReference,
                );
            }

            return new ConversionClassificationEvidence(
                'sixth-bound-source',
                $query->eventReference === 'SIX-BOUND-1' ? PurchaseHistoryStatus::First : PurchaseHistoryStatus::Repeat,
                evidenceReference: 'sixth-evidence:' . $query->eventReference,
            );
        }
    });

    $payload = [
        'customer_type' => 'user',
        'customer_id' => 'sixth-bound-cust',
        'occurred_at' => CarbonImmutable::parse('2026-06-03T10:00:00Z'),
    ];
    $first = sixthAuditRecord($affiliate, $program, 'SIX-BOUND-1', $payload);
    $replay = sixthAuditRecord($affiliate, $program, 'SIX-BOUND-1', $payload);
    $second = sixthAuditRecord($affiliate, $program, 'SIX-BOUND-2', [
        ...$payload,
        'occurred_at' => CarbonImmutable::parse('2026-06-03T11:00:00Z'),
    ]);
    $renewal = sixthAuditRecord($affiliate, $program, 'SIX-BOUND-REN-1', [
        ...$payload,
        'conversion_type' => 'renewal',
        'renewal_of' => 'SIX-BOUND-1',
        'subscription_reference' => 'sub-bound',
        'occurred_at' => CarbonImmutable::parse('2026-06-03T12:00:00Z'),
    ]);
    $forgedRenewal = sixthAuditRecord($affiliate, $program, 'SIX-BOUND-REN-2', [
        ...$payload,
        'conversion_type' => 'renewal',
        'renewal_of' => 'SIX-BOUND-1',
        'subscription_reference' => 'sub-forged',
        'occurred_at' => CarbonImmutable::parse('2026-06-03T13:00:00Z'),
    ]);
    $renewalDecision = app(ConversionDecisionReader::class)->decisionFor((string) $renewal->id);
    $forgedDecision = app(ConversionDecisionReader::class)->decisionFor((string) $forgedRenewal->id);
    $forgedContext = $forgedDecision->snapshot['pricing_context'] ?? [];

    expect($first?->commissionMinor)->toBe(2000)
        ->and($replay?->commissionMinor)->toBe(2000)
        ->and($second?->commissionMinor)->toBe(2500)
        ->and($renewal?->commissionMinor)->toBe(3000)
        ->and($forgedRenewal?->commissionMinor)->toBe(1000)
        ->and($renewalDecision->snapshot['pricing_context']['is_renewal'] ?? null)->toBeTrue()
        ->and($renewalDecision->snapshot['pricing_context']['renewal_subscription_reference'] ?? null)->toBe('sub-bound')
        ->and($forgedContext['purchase_classification'] ?? null)->toBe('unknown')
        ->and($forgedContext)->toHaveKey('is_renewal')
        ->and($forgedContext['is_renewal'])->toBeNull()
        ->and($state->calls)->toBe(4)
        ->and(AffiliateConversion::query()->where('external_reference', 'SIX-BOUND-1')->count())->toBe(1);
});

test('customer classification locks serialize concurrent purchase evaluation per customer', function (): void {
    $first = DB::connection('testing');
    $configuration = $first->getConfig();
    config(['database.connections.sixth_lock_peer' => $configuration]);
    DB::purge('sixth_lock_peer');
    $peer = DB::connection('sixth_lock_peer');

    try {
        $peer->statement("SET lock_timeout = '200ms'");
        expect($first->selectOne('SELECT pg_backend_pid() AS pid')->pid)
            ->not->toBe($peer->selectOne('SELECT pg_backend_pid() AS pid')->pid);

        ConversionCustomerLock::acquire($first, 'user', 'owner-sixth', 'customer', 'sixth-lock-customer');

        expect(fn () => $peer->transaction(
            fn () => ConversionCustomerLock::acquire($peer, 'user', 'owner-sixth', 'customer', 'sixth-lock-customer'),
            attempts: 1,
        ))->toThrow(QueryException::class);

        $peer->transaction(
            fn () => ConversionCustomerLock::acquire($peer, 'user', 'owner-sixth', 'customer', 'sixth-lock-other'),
            attempts: 1,
        );
    } finally {
        DB::purge('sixth_lock_peer');
    }
});

test('cumulative partial line refunds release the frozen budget reservation and count', function (): void {
    $program = sixthAuditProgram('sixth-refund');
    sixthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 10000,
            'program_count' => 5,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = sixthAuditAffiliate('SIX-REFUND');

    $recorded = sixthAuditRecord($affiliate, $program, 'SIX-REFUND-1', [
        'customer_type' => 'user',
        'customer_id' => 'sixth-refund-cust',
        'occurred_at' => CarbonImmutable::parse('2026-06-05T10:00:00Z'),
        'lines' => [[
            'key' => 'line-1',
            'sku' => 'REFUND-SKU',
            'quantity' => 2,
            'unit_price_minor' => 5000,
            'discount_minor' => 0,
            'tax_minor' => 0,
        ]],
        'order_discount_minor' => 0,
        'order_shipping_minor' => 0,
    ]);
    $conversion = AffiliateConversion::query()->findOrFail($recorded->id);
    $commitment = sixthAuditCommitment($program);

    expect($conversion->commission_minor)->toBe(1000)
        ->and($conversion->budget_reserved_minor)->toBe(1000)
        ->and($conversion->budget_committed_minor)->toBe(1000)
        ->and($conversion->budget_committed_count)->toBe(1)
        ->and($commitment->committed_minor)->toBe(1000)
        ->and($commitment->released_minor)->toBe(0)
        ->and($commitment->committed_count)->toBe(1);

    $first = app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => 'line-1', 'quantity' => 1],
    ], 'SIX-REFUND-A');

    expect($first->commission_minor)->toBe(-500)
        ->and($conversion->fresh()->budget_committed_minor)->toBe(500)
        ->and($conversion->fresh()->budget_committed_count)->toBe(1)
        ->and($commitment->fresh()->released_minor)->toBe(500)
        ->and($commitment->fresh()->committed_count)->toBe(1);

    $firstReplay = app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => 'line-1', 'quantity' => 1],
    ], 'SIX-REFUND-A');

    expect((string) $firstReplay->getKey())->toBe((string) $first->getKey())
        ->and($conversion->fresh()->budget_committed_minor)->toBe(500)
        ->and($commitment->fresh()->released_minor)->toBe(500);

    $second = app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => 'line-1', 'quantity' => 1],
    ], 'SIX-REFUND-B');

    expect($second->commission_minor)->toBe(-500)
        ->and($conversion->fresh()->budget_committed_minor)->toBe(0)
        ->and($conversion->fresh()->budget_committed_count)->toBe(0)
        ->and($commitment->fresh()->released_minor)->toBe(1000)
        ->and($commitment->fresh()->committed_count)->toBe(0)
        ->and($commitment->fresh()->outstandingMinor())->toBe(0);

    $secondReplay = app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => 'line-1', 'quantity' => 1],
    ], 'SIX-REFUND-B');

    expect((string) $secondReplay->getKey())->toBe((string) $second->getKey())
        ->and($commitment->fresh()->released_minor)->toBe(1000)
        ->and($commitment->fresh()->committed_count)->toBe(0);
});

test('voiding a partially refunded conversion releases the remaining budget and count', function (): void {
    $program = sixthAuditProgram('sixth-void');
    sixthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 10000,
            'program_count' => 5,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = sixthAuditAffiliate('SIX-VOID');

    $recorded = sixthAuditRecord($affiliate, $program, 'SIX-VOID-1', [
        'occurred_at' => CarbonImmutable::parse('2026-06-05T10:00:00Z'),
        'lines' => [[
            'key' => 'void-line',
            'sku' => 'VOID-SKU',
            'quantity' => 2,
            'unit_price_minor' => 5000,
            'discount_minor' => 0,
            'tax_minor' => 0,
        ]],
        'order_discount_minor' => 0,
        'order_shipping_minor' => 0,
    ]);
    $conversion = AffiliateConversion::query()->findOrFail($recorded->id);
    $commitment = sixthAuditCommitment($program);

    $adjustment = app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => 'void-line', 'quantity' => 1],
    ], 'SIX-VOID-REFUND');

    expect($conversion->fresh()->budget_committed_minor)->toBe(500)
        ->and($commitment->fresh()->released_minor)->toBe(500)
        ->and($commitment->fresh()->committed_count)->toBe(1);

    app(ConversionAdministration::class)->voidConversion((string) $conversion->getKey(), 'voided after partial refund');

    expect($conversion->fresh()->budget_committed_minor)->toBe(0)
        ->and($conversion->fresh()->budget_committed_count)->toBe(0)
        ->and($commitment->fresh()->released_minor)->toBe(1000)
        ->and($commitment->fresh()->committed_count)->toBe(0)
        ->and($commitment->fresh()->outstandingMinor())->toBe(0)
        ->and($adjustment->fresh()->rejected_at?->toIso8601String())->toBe($conversion->fresh()->rejected_at?->toIso8601String());
});

test('fx budget release rounds cumulatively from the original reservation in budget currency', function (): void {
    $program = sixthAuditProgram('sixth-fx-refund');
    sixthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 10000,
            'program_count' => 5,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = sixthAuditAffiliate('SIX-FX-REFUND');

    $provider = new class implements FinancialRevenueRateProvider
    {
        public function rate(string $from, string $to, DateTimeInterface $asOf, ?RecordReference $owner): ?string
        {
            return $from === 'EUR' && $to === 'USD' ? '1.25' : null;
        }
    };
    app()->instance(FinancialRevenueRateProvider::class, $provider);

    try {
        $recorded = sixthAuditRecord($affiliate, $program, 'SIX-FX-REFUND-1', [
            'commission_currency' => 'EUR',
            'subtotal' => 10002,
            'total' => 10002,
            'occurred_at' => CarbonImmutable::parse('2026-06-05T10:00:00Z'),
            'lines' => [[
                'key' => 'fx-line',
                'sku' => 'FX-SKU',
                'quantity' => 3,
                'unit_price_minor' => 3334,
                'discount_minor' => 0,
                'tax_minor' => 0,
            ]],
            'order_discount_minor' => 0,
            'order_shipping_minor' => 0,
        ]);
        $conversion = AffiliateConversion::query()->findOrFail($recorded->id);
        $commitment = sixthAuditCommitment($program);

        expect($conversion->commission_minor)->toBe(1000)
            ->and($conversion->commission_currency)->toBe('EUR')
            ->and($conversion->budget_reserved_minor)->toBe(1250)
            ->and($conversion->budget_committed_minor)->toBe(1250)
            ->and($commitment->released_minor)->toBe(0);

        foreach (['SIX-FX-A', 'SIX-FX-B', 'SIX-FX-C'] as $index => $reference) {
            app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
                ['order_line_key' => 'fx-line', 'quantity' => 1],
            ], $reference);

            $expectedRemaining = match ($index) {
                0 => 834,
                1 => 416,
                default => 0,
            };
            $expectedReleased = 1250 - $expectedRemaining;

            expect($conversion->fresh()->budget_committed_minor)->toBe($expectedRemaining)
                ->and($commitment->fresh()->released_minor)->toBe($expectedReleased)
                ->and($commitment->fresh()->committed_count)->toBe($index === 2 ? 0 : 1)
                ->and($conversion->fresh()->budget_committed_count)->toBe($index === 2 ? 0 : 1);
        }
    } finally {
        app()->forgetInstance(FinancialRevenueRateProvider::class);
    }
});

test('zero-commission full line refunds release the consumed count budget', function (): void {
    $program = sixthAuditProgram('sixth-zero-refund');
    sixthAuditActivate($program, [
        'commission_value' => 0,
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_count' => 2,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = sixthAuditAffiliate('SIX-ZERO-REFUND');

    $recorded = sixthAuditRecord($affiliate, $program, 'SIX-ZERO-1', [
        'occurred_at' => CarbonImmutable::parse('2026-06-05T10:00:00Z'),
        'lines' => [[
            'key' => 'zero-line',
            'sku' => 'ZERO-SKU',
            'quantity' => 1,
            'unit_price_minor' => 10000,
            'discount_minor' => 0,
            'tax_minor' => 0,
        ]],
        'order_discount_minor' => 0,
        'order_shipping_minor' => 0,
    ]);
    $conversion = AffiliateConversion::query()->findOrFail($recorded->id);
    $commitment = sixthAuditCommitment($program);

    expect($conversion->commission_minor)->toBe(0)
        ->and($conversion->budget_committed_minor)->toBe(0)
        ->and($conversion->budget_committed_count)->toBe(1)
        ->and($commitment->committed_count)->toBe(1)
        ->and($commitment->outstandingMinor())->toBe(0);

    app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => 'zero-line', 'quantity' => 1],
    ], 'SIX-ZERO-REFUND-A');

    expect($conversion->fresh()->budget_committed_count)->toBe(0)
        ->and($commitment->fresh()->committed_count)->toBe(0);
});

test('reconciliation partial refund corrections release budget cumulatively and release count on full refund', function (): void {
    $program = sixthAuditProgram('sixth-reconcile');
    sixthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 10000,
            'program_count' => 5,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = sixthAuditAffiliate('SIX-RECONCILE');
    $occurredAt = CarbonImmutable::parse('2026-06-05T10:00:00Z');

    $recorded = sixthAuditRecord($affiliate, $program, 'SIX-RECONCILE-1', [
        'occurred_at' => $occurredAt,
    ]);
    $conversion = AffiliateConversion::query()->findOrFail($recorded->id);
    $commitment = sixthAuditCommitment($program);
    $row = [
        'external_reference' => 'SIX-RECONCILE-1',
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'currency' => 'USD',
        'occurred_at' => $occurredAt->toIso8601String(),
        'event_type' => 'purchase',
        'conversion_type' => 'purchase',
        'refunded_value_minor' => 5000,
        'refunded_commission_minor' => 500,
    ];

    $bind = static function (array $rows): void {
        app()->instance(AuthoritativeConversionSource::class, new class($rows) implements AuthoritativeConversionSource
        {
            public function __construct(private array $rows) {}

            public function expectedSales(): iterable
            {
                return $this->rows;
            }
        });
    };

    $bind([$row]);
    $reconciliation = app(ConversionReconciliation::class);
    expect($reconciliation->run())->toBe(1);
    $firstDiscrepancy = AffiliateReconciliationDiscrepancy::query()->where('kind', 'missing_refund_reversal')->where('status', 'open')->sole();
    $firstResolution = $reconciliation->resolve((string) $firstDiscrepancy->getKey());

    expect($firstResolution['action'])->toBe('created_adjustment')
        ->and($conversion->fresh()->budget_committed_minor)->toBe(500)
        ->and($conversion->fresh()->budget_committed_count)->toBe(1)
        ->and($commitment->fresh()->released_minor)->toBe(500)
        ->and($commitment->fresh()->committed_count)->toBe(1)
        ->and($reconciliation->run())->toBe(0);

    $bind([array_merge($row, [
        'refunded_value_minor' => 10000,
        'refunded_commission_minor' => 1000,
    ])]);
    $reconciliation = app(ConversionReconciliation::class);
    expect($reconciliation->run())->toBe(1);
    $secondDiscrepancy = AffiliateReconciliationDiscrepancy::query()->where('kind', 'missing_refund_reversal')->where('status', 'open')->sole();
    $secondResolution = $reconciliation->resolve((string) $secondDiscrepancy->getKey());

    expect($secondResolution['action'])->toBe('created_adjustment')
        ->and($conversion->fresh()->budget_committed_minor)->toBe(0)
        ->and($conversion->fresh()->budget_committed_count)->toBe(0)
        ->and($commitment->fresh()->released_minor)->toBe(1000)
        ->and($commitment->fresh()->committed_count)->toBe(0)
        ->and($reconciliation->run())->toBe(0);
});

test('positive correction restores partial refund budget commitment and is idempotent', function (): void {
    $program = sixthAuditProgram('sixth-restore-partial');
    sixthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 10000,
            'program_count' => 5,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = sixthAuditAffiliate('SIX-RESTORE-PARTIAL');
    $occurredAt = CarbonImmutable::parse('2026-06-05T10:00:00Z');

    $recorded = sixthAuditRecord($affiliate, $program, 'SIX-RESTORE-1', [
        'occurred_at' => $occurredAt,
        'lines' => [[
            'key' => 'restore-line',
            'sku' => 'RESTORE-SKU',
            'quantity' => 2,
            'unit_price_minor' => 5000,
            'discount_minor' => 0,
            'tax_minor' => 0,
        ]],
        'order_discount_minor' => 0,
        'order_shipping_minor' => 0,
    ]);
    $conversion = AffiliateConversion::query()->findOrFail($recorded->id);
    $commitment = sixthAuditCommitment($program);

    app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => 'restore-line', 'quantity' => 1],
    ], 'SIX-RESTORE-REFUND');

    expect($conversion->fresh()->budget_committed_minor)->toBe(500)
        ->and($commitment->fresh()->released_minor)->toBe(500)
        ->and($commitment->fresh()->committed_count)->toBe(1);

    sixthAuditBindSource([[
        'external_reference' => 'SIX-RESTORE-1',
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'value_minor' => 15000,
        'commission_minor' => 1500,
        'currency' => 'USD',
        'occurred_at' => $occurredAt->toIso8601String(),
        'event_type' => 'purchase',
        'conversion_type' => 'purchase',
        'refunded_value_minor' => 5000,
        'refunded_commission_minor' => 500,
    ]]);
    $reconciliation = app(ConversionReconciliation::class);
    expect($reconciliation->run())->toBe(1);
    $discrepancy = AffiliateReconciliationDiscrepancy::query()
        ->where('kind', 'incorrect_amount')
        ->where('status', 'open')
        ->sole();
    $resolution = $reconciliation->resolve((string) $discrepancy->getKey());
    $adjustment = AffiliateConversion::query()->findOrFail($resolution['adjustment_id']);

    expect($resolution['action'])->toBe('created_adjustment')
        ->and($adjustment->commission_minor)->toBe(500)
        ->and($adjustment->value_minor)->toBe(5000)
        ->and($conversion->fresh()->commission_minor)->toBe(1000)
        ->and($conversion->fresh()->budget_committed_minor)->toBe(1000)
        ->and($conversion->fresh()->budget_committed_count)->toBe(1)
        ->and($commitment->fresh()->released_minor)->toBe(0)
        ->and($commitment->fresh()->committed_count)->toBe(1)
        ->and($commitment->fresh()->outstandingMinor())->toBe(1000)
        ->and($conversion->fresh()->metadata)->not->toHaveKey('budget_uncovered_minor');

    app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $conversion->getKey());
    app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $conversion->getKey());

    expect($conversion->fresh()->budget_committed_minor)->toBe(1000)
        ->and($commitment->fresh()->released_minor)->toBe(0)
        ->and($commitment->fresh()->outstandingMinor())->toBe(1000)
        ->and($reconciliation->run())->toBe(0);
});

test('positive correction reinstates count and FX reservation after full refund and replays idempotently', function (): void {
    $program = sixthAuditProgram('sixth-restore-full');
    sixthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 10000,
            'program_count' => 5,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = sixthAuditAffiliate('SIX-RESTORE-FULL');
    $occurredAt = CarbonImmutable::parse('2026-06-05T10:00:00Z');

    $provider = new class implements FinancialRevenueRateProvider
    {
        public function rate(string $from, string $to, DateTimeInterface $asOf, ?RecordReference $owner): ?string
        {
            return $from === 'EUR' && $to === 'USD' ? '1.25' : null;
        }
    };
    app()->instance(FinancialRevenueRateProvider::class, $provider);

    try {
        $recorded = sixthAuditRecord($affiliate, $program, 'SIX-RESTORE-FULL-1', [
            'commission_currency' => 'EUR',
            'occurred_at' => $occurredAt,
            'lines' => [[
                'key' => 'restore-full-line',
                'sku' => 'RESTORE-FULL-SKU',
                'quantity' => 1,
                'unit_price_minor' => 10000,
                'discount_minor' => 0,
                'tax_minor' => 0,
            ]],
            'order_discount_minor' => 0,
            'order_shipping_minor' => 0,
        ]);
        $conversion = AffiliateConversion::query()->findOrFail($recorded->id);
        $commitment = sixthAuditCommitment($program);

        app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
            ['order_line_key' => 'restore-full-line', 'quantity' => 1],
        ], 'SIX-RESTORE-FULL-REFUND');

        expect($conversion->fresh()->budget_committed_minor)->toBe(0)
            ->and($conversion->fresh()->budget_committed_count)->toBe(0)
            ->and($commitment->fresh()->released_minor)->toBe(1250)
            ->and($commitment->fresh()->committed_count)->toBe(0);

        sixthAuditBindSource([[
            'external_reference' => 'SIX-RESTORE-FULL-1',
            'affiliate_id' => (string) $affiliate->getKey(),
            'program_id' => (string) $program->getKey(),
            'value_minor' => 20000,
            'commission_minor' => 2000,
            'currency' => 'EUR',
            'occurred_at' => $occurredAt->toIso8601String(),
            'event_type' => 'purchase',
            'conversion_type' => 'purchase',
            'refunded_value_minor' => 10000,
            'refunded_commission_minor' => 1000,
        ]]);
        $reconciliation = app(ConversionReconciliation::class);
        expect($reconciliation->run())->toBe(1);
        $discrepancy = AffiliateReconciliationDiscrepancy::query()
            ->where('kind', 'incorrect_amount')
            ->where('status', 'open')
            ->sole();
        $resolution = $reconciliation->resolve((string) $discrepancy->getKey());

        expect($resolution['action'])->toBe('created_adjustment')
            ->and($conversion->fresh()->commission_minor)->toBe(1000)
            ->and($conversion->fresh()->commission_currency)->toBe('EUR')
            ->and($conversion->fresh()->budget_reserved_minor)->toBe(1250)
            ->and($conversion->fresh()->budget_committed_minor)->toBe(1250)
            ->and($conversion->fresh()->budget_committed_count)->toBe(1)
            ->and($commitment->fresh()->released_minor)->toBe(0)
            ->and($commitment->fresh()->committed_count)->toBe(1)
            ->and($commitment->fresh()->outstandingMinor())->toBe(1250)
            ->and($conversion->fresh()->metadata)->not->toHaveKey('budget_uncovered_minor');

        app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $conversion->getKey());
        app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $conversion->getKey());

        expect($conversion->fresh()->budget_committed_minor)->toBe(1250)
            ->and($conversion->fresh()->budget_committed_count)->toBe(1)
            ->and($commitment->fresh()->released_minor)->toBe(0)
            ->and($commitment->fresh()->committed_count)->toBe(1)
            ->and($commitment->fresh()->outstandingMinor())->toBe(1250)
            ->and($reconciliation->run())->toBe(0);
    } finally {
        app()->forgetInstance(FinancialRevenueRateProvider::class);
    }
});

test('positive correction records uncovered liability when the cap is exhausted without phantom budget', function (): void {
    $program = sixthAuditProgram('sixth-restore-cap');
    sixthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 1000,
            'program_count' => 2,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = sixthAuditAffiliate('SIX-RESTORE-CAP');
    $occurredAt = CarbonImmutable::parse('2026-06-05T10:00:00Z');

    $recorded = sixthAuditRecord($affiliate, $program, 'SIX-RESTORE-CAP-1', [
        'occurred_at' => $occurredAt,
        'lines' => [[
            'key' => 'cap-line',
            'sku' => 'CAP-SKU',
            'quantity' => 2,
            'unit_price_minor' => 5000,
            'discount_minor' => 0,
            'tax_minor' => 0,
        ]],
        'order_discount_minor' => 0,
        'order_shipping_minor' => 0,
    ]);
    $conversion = AffiliateConversion::query()->findOrFail($recorded->id);
    $commitment = sixthAuditCommitment($program);

    app(OrderLineRefundReversal::class)->reverseLines((string) $conversion->getKey(), [
        ['order_line_key' => 'cap-line', 'quantity' => 1],
    ], 'SIX-RESTORE-CAP-REFUND');

    $secondRecorded = sixthAuditRecord($affiliate, $program, 'SIX-RESTORE-CAP-2', [
        'subtotal' => 5000,
        'total' => 5000,
        'occurred_at' => $occurredAt->addHour(),
    ]);
    $second = AffiliateConversion::query()->findOrFail($secondRecorded->id);

    expect($conversion->fresh()->budget_committed_minor)->toBe(500)
        ->and($second->budget_committed_minor)->toBe(500)
        ->and($commitment->fresh()->outstandingMinor())->toBe(1000)
        ->and($commitment->fresh()->committed_count)->toBe(2);

    sixthAuditBindSource([[
        'external_reference' => 'SIX-RESTORE-CAP-1',
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'value_minor' => 15000,
        'commission_minor' => 1500,
        'currency' => 'USD',
        'occurred_at' => $occurredAt->toIso8601String(),
        'event_type' => 'purchase',
        'conversion_type' => 'purchase',
        'refunded_value_minor' => 5000,
        'refunded_commission_minor' => 500,
    ]]);
    $reconciliation = app(ConversionReconciliation::class);
    expect($reconciliation->run())->toBe(1);
    $discrepancy = AffiliateReconciliationDiscrepancy::query()
        ->where('kind', 'incorrect_amount')
        ->where('status', 'open')
        ->sole();
    $resolution = $reconciliation->resolve((string) $discrepancy->getKey());

    expect($resolution['action'])->toBe('created_adjustment')
        ->and($conversion->fresh()->commission_minor)->toBe(1000)
        ->and($conversion->fresh()->budget_committed_minor)->toBe(500)
        ->and($conversion->fresh()->budget_committed_count)->toBe(1)
        ->and($commitment->fresh()->released_minor)->toBe(500)
        ->and($commitment->fresh()->outstandingMinor())->toBe(1000)
        ->and($conversion->fresh()->metadata['budget_uncovered_currency'] ?? null)->toBe('USD')
        ->and($conversion->fresh()->metadata['budget_uncovered_minor'] ?? null)->toBe(500)
        ->and($conversion->fresh()->metadata['budget_uncovered_count'] ?? null)->toBe(0);

    app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $conversion->getKey());

    expect($conversion->fresh()->budget_committed_minor)->toBe(500)
        ->and($commitment->fresh()->outstandingMinor())->toBe(1000)
        ->and($conversion->fresh()->metadata['budget_uncovered_minor'] ?? null)->toBe(500);

    app(ConversionAdministration::class)->voidConversion((string) $second->getKey(), 'released capacity');
    app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $conversion->getKey());

    expect($conversion->fresh()->budget_committed_minor)->toBe(1000)
        ->and($commitment->fresh()->outstandingMinor())->toBe(1000)
        ->and($commitment->fresh()->committed_count)->toBe(1)
        ->and($conversion->fresh()->metadata)->not->toHaveKey('budget_uncovered_minor')
        ->and($conversion->fresh()->metadata)->not->toHaveKey('budget_uncovered_count')
        ->and($conversion->fresh()->metadata)->not->toHaveKey('budget_uncovered_currency');
});

test('positive correction above original commits budget at the frozen rate and beyond original reservation', function (): void {
    $program = sixthAuditProgram('sixth-over-original');
    sixthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 10000,
            'program_count' => 5,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = sixthAuditAffiliate('SIX-OVER-ORIGINAL');
    $occurredAt = CarbonImmutable::parse('2026-06-05T10:00:00Z');
    $rates = new stdClass;
    $rates->eurUsd = '1.25';
    app()->instance(FinancialRevenueRateProvider::class, new class($rates) implements FinancialRevenueRateProvider
    {
        public function __construct(private object $rates) {}

        public function rate(string $from, string $to, DateTimeInterface $asOf, ?RecordReference $owner): ?string
        {
            return $from === 'EUR' && $to === 'USD' ? $this->rates->eurUsd : null;
        }
    });

    try {
        $recorded = sixthAuditRecord($affiliate, $program, 'SIX-OVER-1', [
            'commission_currency' => 'EUR',
            'occurred_at' => $occurredAt,
        ]);
        $conversion = AffiliateConversion::query()->findOrFail($recorded->id);
        $commitment = sixthAuditCommitment($program);

        expect($conversion->commission_minor)->toBe(1000)
            ->and($conversion->budget_currency)->toBe('USD')
            ->and($conversion->budget_rate)->toBe('1.25')
            ->and($conversion->budget_requested_minor)->toBe(1250)
            ->and($conversion->budget_requested_count)->toBe(1)
            ->and($conversion->budget_reserved_minor)->toBe(1250)
            ->and($conversion->budget_reserved_count)->toBe(1)
            ->and($conversion->budget_committed_minor)->toBe(1250)
            ->and($commitment->committed_minor)->toBe(1250)
            ->and($commitment->released_minor)->toBe(0);

        $rates->eurUsd = '2.00';
        sixthAuditBindSource([[
            'external_reference' => 'SIX-OVER-1',
            'affiliate_id' => (string) $affiliate->getKey(),
            'program_id' => (string) $program->getKey(),
            'value_minor' => 15000,
            'commission_minor' => 1500,
            'currency' => 'EUR',
            'occurred_at' => $occurredAt->toIso8601String(),
            'event_type' => 'purchase',
            'conversion_type' => 'purchase',
        ]]);
        $reconciliation = app(ConversionReconciliation::class);
        expect($reconciliation->run())->toBe(1);
        $discrepancy = AffiliateReconciliationDiscrepancy::query()
            ->where('kind', 'incorrect_amount')
            ->where('status', 'open')
            ->sole();
        $resolution = $reconciliation->resolve((string) $discrepancy->getKey());
        $adjustment = AffiliateConversion::query()->findOrFail($resolution['adjustment_id']);

        expect($resolution['action'])->toBe('created_adjustment')
            ->and($adjustment->commission_minor)->toBe(500)
            ->and($conversion->fresh()->commission_minor)->toBe(1000)
            ->and($conversion->fresh()->budget_rate)->toBe('1.25')
            ->and($conversion->fresh()->budget_requested_minor)->toBe(1250)
            ->and($conversion->fresh()->budget_reserved_minor)->toBe(1250)
            ->and($conversion->fresh()->budget_committed_minor)->toBe(1875)
            ->and($conversion->fresh()->budget_committed_count)->toBe(1)
            ->and($commitment->fresh()->committed_minor)->toBe(1875)
            ->and($commitment->fresh()->released_minor)->toBe(0)
            ->and($commitment->fresh()->committed_count)->toBe(1)
            ->and($commitment->fresh()->outstandingMinor())->toBe(1875)
            ->and($conversion->fresh()->metadata)->not->toHaveKey('budget_uncovered_minor');

        app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $conversion->getKey());
        app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $conversion->getKey());

        expect($conversion->fresh()->budget_committed_minor)->toBe(1875)
            ->and($commitment->fresh()->committed_minor)->toBe(1875)
            ->and($commitment->fresh()->released_minor)->toBe(0)
            ->and($commitment->fresh()->outstandingMinor())->toBe(1875)
            ->and($reconciliation->run())->toBe(0);
    } finally {
        app()->forgetInstance(FinancialRevenueRateProvider::class);
    }
});

test('zero original commission becoming payable commits budget using the frozen rate and original count obligation', function (): void {
    $program = sixthAuditProgram('sixth-zero-positive');
    sixthAuditActivate($program, [
        'commission_value' => 0,
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 10000,
            'program_count' => 5,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = sixthAuditAffiliate('SIX-ZERO-POSITIVE');
    $occurredAt = CarbonImmutable::parse('2026-06-05T10:00:00Z');
    $rates = new stdClass;
    $rates->eurUsd = '1.25';
    app()->instance(FinancialRevenueRateProvider::class, new class($rates) implements FinancialRevenueRateProvider
    {
        public function __construct(private object $rates) {}

        public function rate(string $from, string $to, DateTimeInterface $asOf, ?RecordReference $owner): ?string
        {
            return $from === 'EUR' && $to === 'USD' ? $this->rates->eurUsd : null;
        }
    });

    try {
        $recorded = sixthAuditRecord($affiliate, $program, 'SIX-ZERO-POSITIVE-1', [
            'commission_currency' => 'EUR',
            'occurred_at' => $occurredAt,
        ]);
        $conversion = AffiliateConversion::query()->findOrFail($recorded->id);
        $commitment = sixthAuditCommitment($program);

        expect($conversion->commission_minor)->toBe(0)
            ->and($conversion->budget_commitment_id)->not->toBeNull()
            ->and($conversion->budget_currency)->toBe('USD')
            ->and($conversion->budget_rate)->toBe('1.25')
            ->and($conversion->budget_requested_minor)->toBe(0)
            ->and($conversion->budget_requested_count)->toBe(1)
            ->and($conversion->budget_reserved_minor)->toBe(0)
            ->and($conversion->budget_reserved_count)->toBe(1)
            ->and($conversion->budget_committed_minor)->toBe(0)
            ->and($conversion->budget_committed_count)->toBe(1)
            ->and($commitment->committed_minor)->toBe(0)
            ->and($commitment->committed_count)->toBe(1);

        $rates->eurUsd = '2.00';
        sixthAuditBindSource([[
            'external_reference' => 'SIX-ZERO-POSITIVE-1',
            'affiliate_id' => (string) $affiliate->getKey(),
            'program_id' => (string) $program->getKey(),
            'value_minor' => 10000,
            'commission_minor' => 500,
            'currency' => 'EUR',
            'occurred_at' => $occurredAt->toIso8601String(),
            'event_type' => 'purchase',
            'conversion_type' => 'purchase',
        ]]);
        $reconciliation = app(ConversionReconciliation::class);
        expect($reconciliation->run())->toBe(1);
        $discrepancy = AffiliateReconciliationDiscrepancy::query()
            ->where('kind', 'incorrect_amount')
            ->where('status', 'open')
            ->sole();
        $resolution = $reconciliation->resolve((string) $discrepancy->getKey());
        $adjustment = AffiliateConversion::query()->findOrFail($resolution['adjustment_id']);

        expect($resolution['action'])->toBe('created_adjustment')
            ->and($adjustment->commission_minor)->toBe(500)
            ->and($conversion->fresh()->commission_minor)->toBe(0)
            ->and($conversion->fresh()->budget_rate)->toBe('1.25')
            ->and($conversion->fresh()->budget_requested_minor)->toBe(0)
            ->and($conversion->fresh()->budget_reserved_minor)->toBe(0)
            ->and($conversion->fresh()->budget_committed_minor)->toBe(625)
            ->and($conversion->fresh()->budget_committed_count)->toBe(1)
            ->and($commitment->fresh()->committed_minor)->toBe(625)
            ->and($commitment->fresh()->released_minor)->toBe(0)
            ->and($commitment->fresh()->committed_count)->toBe(1)
            ->and($commitment->fresh()->outstandingMinor())->toBe(625)
            ->and($conversion->fresh()->metadata)->not->toHaveKey('budget_uncovered_minor');

        app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $conversion->getKey());

        expect($conversion->fresh()->budget_committed_minor)->toBe(625)
            ->and($commitment->fresh()->committed_minor)->toBe(625)
            ->and($commitment->fresh()->outstandingMinor())->toBe(625)
            ->and($reconciliation->run())->toBe(0);
    } finally {
        app()->forgetInstance(FinancialRevenueRateProvider::class);
    }
});

test('refunding an initially exhausted conversion clears stale uncovered evidence', function (): void {
    $program = sixthAuditProgram('sixth-exhausted-refund');
    sixthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 1000,
            'program_count' => 5,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = sixthAuditAffiliate('SIX-EXHAUSTED-REFUND');
    $occurredAt = CarbonImmutable::parse('2026-06-05T10:00:00Z');

    sixthAuditRecord($affiliate, $program, 'SIX-EXHAUSTED-1', [
        'occurred_at' => $occurredAt,
    ]);
    $recorded = sixthAuditRecord($affiliate, $program, 'SIX-EXHAUSTED-2', [
        'occurred_at' => $occurredAt->addHour(),
    ]);
    $conversion = AffiliateConversion::query()->findOrFail($recorded->id);
    $commitment = sixthAuditCommitment($program);

    expect($conversion->commission_minor)->toBe(1000)
        ->and($conversion->budget_requested_minor)->toBe(1000)
        ->and($conversion->budget_requested_count)->toBe(1)
        ->and($conversion->budget_reserved_minor)->toBe(0)
        ->and($conversion->budget_reserved_count)->toBe(0)
        ->and($conversion->budget_committed_minor)->toBe(0)
        ->and($conversion->budget_committed_count)->toBe(0)
        ->and($conversion->metadata['budget_shortfall_minor'] ?? null)->toBe(1000)
        ->and($conversion->metadata['budget_shortfall_count'] ?? null)->toBe(1)
        ->and($conversion->metadata['budget_uncovered_minor'] ?? null)->toBe(1000)
        ->and($conversion->metadata['budget_uncovered_count'] ?? null)->toBe(1)
        ->and($commitment->committed_minor)->toBe(1000)
        ->and($commitment->outstandingMinor())->toBe(1000);

    sixthAuditBindSource([[
        'external_reference' => 'SIX-EXHAUSTED-2',
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'currency' => 'USD',
        'occurred_at' => $occurredAt->addHour()->toIso8601String(),
        'event_type' => 'purchase',
        'conversion_type' => 'purchase',
        'refunded_value_minor' => 10000,
        'refunded_commission_minor' => 1000,
    ]]);
    $reconciliation = app(ConversionReconciliation::class);
    expect($reconciliation->run())->toBe(1);
    $discrepancy = AffiliateReconciliationDiscrepancy::query()
        ->where('kind', 'missing_refund_reversal')
        ->where('status', 'open')
        ->sole();
    $resolution = $reconciliation->resolve((string) $discrepancy->getKey());
    $adjustment = AffiliateConversion::query()->findOrFail($resolution['adjustment_id']);

    expect($resolution['action'])->toBe('created_adjustment')
        ->and($adjustment->commission_minor)->toBe(-1000)
        ->and($conversion->fresh()->commission_minor)->toBe(1000)
        ->and($conversion->fresh()->budget_committed_minor)->toBe(0)
        ->and($conversion->fresh()->budget_committed_count)->toBe(0)
        ->and($conversion->fresh()->metadata)->not->toHaveKey('budget_exhausted')
        ->and($conversion->fresh()->metadata)->not->toHaveKey('budget_shortfall_minor')
        ->and($conversion->fresh()->metadata)->not->toHaveKey('budget_shortfall_count')
        ->and($conversion->fresh()->metadata)->not->toHaveKey('budget_uncovered_minor')
        ->and($conversion->fresh()->metadata)->not->toHaveKey('budget_uncovered_count')
        ->and($conversion->fresh()->metadata['budget_committed_minor'] ?? null)->toBe(0)
        ->and($commitment->fresh()->outstandingMinor())->toBe(1000)
        ->and($reconciliation->run())->toBe(0);

    app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $conversion->getKey());

    expect($conversion->fresh()->metadata)->not->toHaveKey('budget_uncovered_minor')
        ->and($commitment->fresh()->outstandingMinor())->toBe(1000);
});

test('capacity restored after an initial exhaustion commits the requested obligation within the cap', function (): void {
    $program = sixthAuditProgram('sixth-capacity-restored');
    sixthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 1000,
            'program_count' => 5,
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = sixthAuditAffiliate('SIX-CAPACITY-RESTORED');
    $occurredAt = CarbonImmutable::parse('2026-06-05T10:00:00Z');

    $firstRecorded = sixthAuditRecord($affiliate, $program, 'SIX-CAPACITY-1', [
        'occurred_at' => $occurredAt,
    ]);
    $first = AffiliateConversion::query()->findOrFail($firstRecorded->id);
    $secondRecorded = sixthAuditRecord($affiliate, $program, 'SIX-CAPACITY-2', [
        'occurred_at' => $occurredAt->addHour(),
    ]);
    $second = AffiliateConversion::query()->findOrFail($secondRecorded->id);
    $commitment = sixthAuditCommitment($program);

    expect($second->budget_requested_minor)->toBe(1000)
        ->and($second->budget_requested_count)->toBe(1)
        ->and($second->budget_reserved_minor)->toBe(0)
        ->and($second->budget_reserved_count)->toBe(0)
        ->and($second->budget_committed_minor)->toBe(0)
        ->and($second->budget_committed_count)->toBe(0)
        ->and($commitment->outstandingMinor())->toBe(1000)
        ->and($commitment->committed_count)->toBe(1);

    app(ConversionAdministration::class)->voidConversion((string) $first->getKey(), 'release cap');

    expect($commitment->fresh()->outstandingMinor())->toBe(0)
        ->and($commitment->fresh()->committed_count)->toBe(0);

    app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $second->getKey());

    expect($second->fresh()->commission_minor)->toBe(1000)
        ->and($second->fresh()->budget_requested_minor)->toBe(1000)
        ->and($second->fresh()->budget_reserved_minor)->toBe(0)
        ->and($second->fresh()->budget_committed_minor)->toBe(1000)
        ->and($second->fresh()->budget_committed_count)->toBe(1)
        ->and($second->fresh()->metadata)->not->toHaveKey('budget_exhausted')
        ->and($second->fresh()->metadata)->not->toHaveKey('budget_shortfall_minor')
        ->and($second->fresh()->metadata)->not->toHaveKey('budget_uncovered_minor')
        ->and($second->fresh()->metadata)->not->toHaveKey('budget_uncovered_count')
        ->and($second->fresh()->metadata['budget_committed_minor'] ?? null)->toBe(1000)
        ->and($commitment->fresh()->committed_minor)->toBe(1000)
        ->and($commitment->fresh()->released_minor)->toBe(0)
        ->and($commitment->fresh()->committed_count)->toBe(1)
        ->and($commitment->fresh()->outstandingMinor())->toBe(1000);

    app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $second->getKey());

    expect($second->fresh()->budget_committed_minor)->toBe(1000)
        ->and($commitment->fresh()->committed_minor)->toBe(1000)
        ->and($commitment->fresh()->released_minor)->toBe(0)
        ->and($commitment->fresh()->outstandingMinor())->toBe(1000);
});

test('equivalent offset timestamps share daily budget scope and release all commitments', function (): void {
    $program = sixthAuditProgram('sixth-utc-budget');
    sixthAuditActivate($program, [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'daily',
            'program_minor' => 1000,
            'member_minor' => 1000,
            'campaigns' => ['launch' => 1000],
        ],
    ], CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $affiliate = sixthAuditAffiliate('SIX-UTC-BUDGET');

    $first = sixthAuditRecord($affiliate, $program, 'SIX-UTC-1', [
        'occurred_at' => CarbonImmutable::parse('2026-06-06T01:00:00+08:00'),
        'campaign_key' => 'launch',
    ]);
    $second = sixthAuditRecord($affiliate, $program, 'SIX-UTC-2', [
        'occurred_at' => CarbonImmutable::parse('2026-06-05T17:00:00Z'),
        'campaign_key' => 'launch',
    ]);
    $conversion = AffiliateConversion::query()->findOrFail($first->id);

    expect($conversion->budget_committed_minor)->toBe(1000)
        ->and(AffiliateConversion::query()->findOrFail($second->id)->budget_committed_minor)->toBe(0);

    $commitments = AffiliateBudgetCommitment::query()->where('program_id', (string) $program->getKey())->get();
    expect($commitments)->toHaveCount(3)
        ->and($commitments->pluck('period_start')->unique()->values()->all())->toBe(['2026-06-05']);

    app(ConversionAdministration::class)->voidConversion((string) $conversion->getKey(), 'release UTC budget');

    foreach ($commitments as $commitment) {
        expect($commitment->fresh()->outstandingMinor())->toBe(0)
            ->and($commitment->fresh()->committed_count)->toBe(0);
    }
});

test('excluded-only orders never consume a count budget reserved for eligible orders', function (): void {
    $program = sixthAuditProgram('sixth-excluded-count');
    $affiliate = sixthAuditAffiliate('SIX-EXCLUDED-COUNT');
    sixthAuditActivate($program, [
        'line_pricing' => ['excluded' => ['skus' => ['BLOCKED']]],
        'budgets' => ['currency' => 'USD', 'period' => 'monthly', 'program_count' => 1],
    ], CarbonImmutable::now()->subDay());

    $excluded = sixthAuditRecord($affiliate, $program, 'SIX-EXCLUDED-ONLY', [
        'lines' => [['key' => 'blocked', 'sku' => 'BLOCKED', 'quantity' => 1, 'unit_price_minor' => 10000]],
    ]);
    $excludedConversion = AffiliateConversion::query()->findOrFail($excluded->id);

    expect($excludedConversion->commission_minor)->toBe(0)
        ->and($excludedConversion->budget_committed_count)->toBe(0)
        ->and(AffiliateBudgetCommitment::query()->where('program_id', $program->id)->sum('committed_count'))->toEqual(0);

    $eligible = sixthAuditRecord($affiliate, $program, 'SIX-ELIGIBLE-COUNT', [
        'lines' => [['key' => 'eligible', 'sku' => 'GOOD', 'quantity' => 1, 'unit_price_minor' => 10000]],
    ]);
    $eligibleConversion = AffiliateConversion::query()->findOrFail($eligible->id);

    expect($eligibleConversion->commission_minor)->toBe(1000)
        ->and($eligibleConversion->budget_committed_count)->toBe(1)
        ->and(sixthAuditCommitment($program)->committed_count)->toBe(1);
});
