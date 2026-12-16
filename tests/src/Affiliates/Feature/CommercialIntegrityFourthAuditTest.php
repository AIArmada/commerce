<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAccess;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAction;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Attribution\Models\ConversionEvidenceClaim;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Conversions\Actions\ApplyConversionAccounting;
use AIArmada\Affiliates\Features\Conversions\Api\AuthoritativeConversionSource;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReconciliation;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateReconciliationDiscrepancy;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAllocationEvidence;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Payouts\States\PendingPayout;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function fourthAuditAffiliate(string $code, array $attributes = []): Affiliate
{
    return Affiliate::create(array_merge([
        'code' => $code,
        'name' => 'Fourth Audit ' . $code,
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ], $attributes));
}

function fourthAuditProgram(string $slug, int $rate = 1000): AffiliateProgram
{
    return AffiliateProgram::create([
        'name' => 'Fourth Audit ' . $slug,
        'slug' => $slug . '-' . uniqid(),
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'requires_approval' => false,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => $rate,
        'currency' => 'USD',
    ]);
}

function fourthAuditConversion(Affiliate $affiliate, string $reference, int $commission = 1000, string $status = ApprovedConversion::class, array $attributes = []): AffiliateConversion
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
        'occurred_at' => CarbonImmutable::now()->subDay(),
    ], $attributes));

    if (! $conversion->save()) {
        throw new RuntimeException('Fourth audit conversion creation was cancelled.');
    }

    if ($status !== RejectedConversion::class) {
        app(ApplyConversionAccounting::class)->handle($conversion);
    }

    return $conversion->fresh();
}

function fourthAuditBindSource(array $rows): void
{
    app()->instance(AuthoritativeConversionSource::class, new class($rows) implements AuthoritativeConversionSource
    {
        /** @param list<array<string, mixed>> $rows */
        public function __construct(private readonly array $rows) {}

        public function expectedSales(): iterable
        {
            return $this->rows;
        }
    });
}

function fourthAuditPayout(Affiliate $affiliate, string $reference, int $total, int $count = 1): AffiliatePayout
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

test('catalog revision covers provider content and stays stable across authoritative pages', function (): void {
    $program = fourthAuditProgram('fourth-catalog');
    $catalog = app(MerchantCatalog::class);
    $programId = (string) $program->getKey();
    $snapshot = $catalog->snapshotById($programId)->payload;
    $page = $catalog->subjectsPage($programId, null, 10);

    expect($snapshot['revision'])->toBe($page['revision'])
        ->and($page['revision'])->toBeString()->not->toBe('')
        ->and($page['total'])->toBeInt()
        ->and($page['complete'])->toBeTrue();

    AffiliateCommissionRule::create([
        'program_id' => $programId,
        'name' => 'Catalog rule',
        'rule_type' => 'product',
        'priority' => 1,
        'conditions' => ['product_id' => ['in' => ['CAT-1']]],
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'is_active' => true,
    ]);
    $withRule = $catalog->subjectsPage($programId, null, 10);

    expect($withRule['revision'])->not->toBe($page['revision'])
        ->and($catalog->snapshotById($programId)->payload['revision'])->toBe($withRule['revision']);

    AffiliateCommissionPromotion::create([
        'program_id' => $programId,
        'name' => 'Catalog promo',
        'bonus_type' => 'flat',
        'bonus_value' => 100,
        'starts_at' => CarbonImmutable::now()->subDay(),
        'ends_at' => CarbonImmutable::now()->addDay(),
    ]);
    $withPromotion = $catalog->subjectsPage($programId, null, 10);

    expect($withPromotion['revision'])->not->toBe($withRule['revision']);

    $program->forceFill(['cookie_lifetime_days' => 45])->save();
    expect($catalog->subjectsPage($programId, null, 10)['revision'])->not->toBe($withPromotion['revision']);
});

test('payout evidence isolates owners, preserves exact source identity and validates completed allocation', function (): void {
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $legId = (string) Str::uuid();
    $programId = (string) Str::uuid();

    [$affiliateA, $conversionA] = OwnerContext::withOwner($ownerA, function () use ($legId, $programId): array {
        $affiliate = fourthAuditAffiliate('OWN-A');
        $payout = fourthAuditPayout($affiliate, 'OWN-PAYOUT-A', 1000);

        return [$affiliate, fourthAuditConversion($affiliate, 'SHARED-REF', 1000, ApprovedConversion::class, [
            'affiliate_payout_id' => (string) $payout->getKey(),
            'accepted_external_leg_id' => $legId,
            'source_ref' => 'offer-a',
            'source_scope' => 'network',
            'affiliate_program_id' => $programId,
        ])];
    });
    [$affiliateB, $conversionB] = OwnerContext::withOwner($ownerB, function (): array {
        $affiliate = fourthAuditAffiliate('OWN-B');

        return [$affiliate, fourthAuditConversion($affiliate, 'SHARED-REF', 1000)];
    });

    $evidence = app(PayoutAllocationEvidence::class);
    $rows = OwnerContext::withOwner($ownerA, fn (): array => $evidence->forSourceReference('SHARED-REF'));

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['conversion_id'])->toBe((string) $conversionA->getKey())
        ->and($rows[0]['owner_id'])->toBe((string) $ownerA->getKey())
        ->and($rows[0]['accepted_external_leg_id'])->toBe($legId)
        ->and($rows[0]['source_ref'])->toBe('offer-a')
        ->and($rows[0]['source_scope'])->toBe('network')
        ->and($rows[0]['program_id'])->toBe($programId)
        ->and(OwnerContext::withOwner($ownerA, fn (): ?array => $evidence->forConversion((string) $conversionB->getKey())))->toBeNull();

    OwnerContext::withOwner($ownerA, function () use ($affiliateA, $conversionA): void {
        $payout = AffiliatePayout::query()->whereKey($conversionA->affiliate_payout_id)->firstOrFail();
        $payout->forceFill([
            'status' => CompletedPayout::class,
            'paid_at' => CarbonImmutable::now()->subMinute(),
            'settlement_confirmation_key' => 'SETTLE-COMPLETE-A',
            'settlement_evidence' => ['outcome' => 'completed'],
        ])->save();
        $conversionA->forceFill([
            'status' => PaidConversion::class,
            'paid_at' => CarbonImmutable::now()->subMinute(),
        ])->save();

        $verified = app(PayoutAllocationEvidence::class)->forConversion((string) $conversionA->getKey());
        expect($verified['state'])->toBe('verified_paid')
            ->and($verified['allocation_valid'])->toBeTrue()
            ->and($verified['verified_paid_minor'])->toBe(1000)
            ->and($verified['verified_paid_at'])->not->toBeNull()
            ->and($verified['settlement_confirmation_key'])->toBe('SETTLE-COMPLETE-A');

        fourthAuditConversion($affiliateA, 'EXTRA-ATTACHED', 500, ApprovedConversion::class, [
            'affiliate_payout_id' => (string) $payout->getKey(),
        ]);

        $invalid = app(PayoutAllocationEvidence::class)->forConversion((string) $conversionA->getKey());
        expect($invalid['allocation_valid'])->toBeFalse()
            ->and($invalid['state'])->toBe('unallocated')
            ->and($invalid['verified_paid_minor'])->toBe(0);
    });

    expect($affiliateB->exists)->toBeTrue();
});

test('payout evidence never treats completed status alone or missing settlement evidence as paid', function (): void {
    $affiliate = fourthAuditAffiliate('PAID-CHECK');
    $payout = fourthAuditPayout($affiliate, 'PAID-CHECK-1', 1000);
    $conversion = fourthAuditConversion($affiliate, 'PAID-CHECK-REF', 1000, ApprovedConversion::class, [
        'affiliate_payout_id' => (string) $payout->getKey(),
    ]);

    $payout->forceFill([
        'status' => CompletedPayout::class,
        'paid_at' => CarbonImmutable::now()->subMinute(),
        'settlement_confirmation_key' => 'KEY-MISSING-EVIDENCE',
        'settlement_evidence' => null,
    ])->save();
    $conversion->forceFill([
        'status' => PaidConversion::class,
        'paid_at' => CarbonImmutable::now()->subMinute(),
    ])->save();

    $evidence = app(PayoutAllocationEvidence::class);
    $missingEvidence = $evidence->forConversion((string) $conversion->getKey());

    expect($missingEvidence['verified_paid_minor'])->toBe(0)
        ->and($missingEvidence['state'])->not->toBe('verified_paid');

    $payoutTwo = fourthAuditPayout($affiliate, 'PAID-CHECK-2', 1000);
    $conversionTwo = fourthAuditConversion($affiliate, 'PAID-CHECK-REF-2', 1000, ApprovedConversion::class, [
        'affiliate_payout_id' => (string) $payoutTwo->getKey(),
    ]);
    $payoutTwo->forceFill([
        'status' => CompletedPayout::class,
        'paid_at' => CarbonImmutable::now()->subMinute(),
        'settlement_confirmation_key' => 'KEY-2',
        'settlement_evidence' => ['outcome' => 'completed'],
    ])->save();

    $conversionStillApproved = $evidence->forConversion((string) $conversionTwo->getKey());

    expect($conversionStillApproved['verified_paid_minor'])->toBe(0)
        ->and($conversionStillApproved['state'])->not->toBe('verified_paid');

    $conversionTwo->forceFill([
        'status' => PaidConversion::class,
        'paid_at' => CarbonImmutable::now()->subMinute(),
    ])->save();

    $verified = $evidence->forConversion((string) $conversionTwo->getKey());

    expect($verified['verified_paid_minor'])->toBe(1000)
        ->and($verified['state'])->toBe('verified_paid');
});

test('payout evidence qualifies refunds by identity and status and supports historical as_of', function (): void {
    $affiliate = fourthAuditAffiliate('PAYOUT-ADJ');
    $payout = fourthAuditPayout($affiliate, 'PAYOUT-ADJ-1', 1000);
    $paidAt = CarbonImmutable::now()->addHour();
    $payout->forceFill([
        'status' => CompletedPayout::class,
        'paid_at' => $paidAt,
        'settlement_confirmation_key' => 'SETTLE-ADJ-1',
        'settlement_evidence' => ['outcome' => 'completed'],
    ])->save();
    $conversion = fourthAuditConversion($affiliate, 'PAYOUT-ADJ-REF', 1000, PaidConversion::class, [
        'affiliate_payout_id' => (string) $payout->getKey(),
        'paid_at' => $paidAt,
    ]);

    $evidence = app(PayoutAllocationEvidence::class);
    $before = $evidence->forConversion((string) $conversion->getKey(), CarbonImmutable::now());
    $after = $evidence->forConversion((string) $conversion->getKey(), CarbonImmutable::now()->addHours(2));

    expect($before['state'])->toBe('allocated')
        ->and($before['verified_paid_minor'])->toBe(0)
        ->and($after['state'])->toBe('verified_paid')
        ->and($after['verified_paid_minor'])->toBe(1000)
        ->and($after['verified_paid_at'])->not->toBeNull();

    fourthAuditConversion($affiliate, 'PAYOUT-ADJ-REF', 0, ApprovedConversion::class, [
        'parent_conversion_id' => (string) $conversion->getKey(),
        'conversion_type' => 'adjustment',
        'commission_minor' => -400,
        'value_minor' => -4000,
        'subtotal_minor' => -4000,
    ]);
    fourthAuditConversion($affiliate, 'PAYOUT-ADJ-REF', 0, ApprovedConversion::class, [
        'parent_conversion_id' => (string) $conversion->getKey(),
        'conversion_type' => 'adjustment',
        'commission_minor' => 200,
        'value_minor' => 2000,
        'subtotal_minor' => 2000,
    ]);
    fourthAuditConversion($affiliate, 'PAYOUT-ADJ-REF', 0, RejectedConversion::class, [
        'parent_conversion_id' => (string) $conversion->getKey(),
        'conversion_type' => 'adjustment',
        'commission_minor' => -100,
        'value_minor' => -1000,
        'subtotal_minor' => -1000,
    ]);
    DB::table((new AffiliateConversion)->getTable())->insert([
        'id' => (string) Str::uuid(),
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'payer_reference' => 'test-payer',
        'parent_conversion_id' => (string) $conversion->getKey(),
        'external_reference' => 'PAYOUT-ADJ-REF',
        'conversion_type' => 'adjustment',
        'event_type' => 'purchase',
        'subtotal_minor' => -3000,
        'value_minor' => -3000,
        'commission_minor' => -300,
        'commission_currency' => 'EUR',
        'status' => 'approved',
        'occurred_at' => CarbonImmutable::now(),
        'created_at' => CarbonImmutable::now(),
        'updated_at' => CarbonImmutable::now(),
    ]);

    $adjusted = $evidence->forConversion((string) $conversion->getKey(), CarbonImmutable::now()->addHours(2));

    expect($adjusted['adjustment_minor'])->toBe(-200)
        ->and($adjusted['reversed_minor'])->toBe(200)
        ->and($adjusted['net_minor'])->toBe(800)
        ->and($adjusted['state'])->toBe('partially_reversed')
        ->and($adjusted['verified_paid_minor'])->toBe(1000);

    AffiliateConversion::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'parent_conversion_id' => (string) $conversion->getKey(),
        'external_reference' => 'PAYOUT-ADJ-REF',
        'conversion_type' => 'reversal',
        'event_type' => 'purchase',
        'subtotal_minor' => 0,
        'value_minor' => 0,
        'commission_minor' => -800,
        'commission_currency' => 'USD',
        'status' => ReversedConversion::class,
        'occurred_at' => CarbonImmutable::now(),
    ]);

    $fullyReversed = $evidence->forConversion((string) $conversion->getKey(), CarbonImmutable::now()->addHours(2));

    expect($fullyReversed['reversal_minor'])->toBe(-800)
        ->and($fullyReversed['reversed_minor'])->toBe(1000)
        ->and($fullyReversed['net_minor'])->toBe(0)
        ->and($fullyReversed['state'])->toBe('reversed');
});

test('reconciliation rejects cross-owner fresh evidence and never touches another owner', function (): void {
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $programA = OwnerContext::withOwner($ownerA, fn (): AffiliateProgram => fourthAuditProgram('cross-owner-a'));
    $programB = OwnerContext::withOwner($ownerB, fn (): AffiliateProgram => fourthAuditProgram('cross-owner-b'));
    [$affiliateA, $affiliateB, $conversionB] = OwnerContext::withOwner($ownerB, function () use ($ownerA): array {
        $affB = fourthAuditAffiliate('CROSS-B');
        $convB = fourthAuditConversion($affB, 'SHARED-RECON-REF', 1000);

        return [OwnerContext::withOwner($ownerA, fn (): Affiliate => fourthAuditAffiliate('CROSS-A')), $affB, $convB];
    });

    $row = [
        'external_reference' => 'SHARED-RECON-REF',
        'affiliate_id' => (string) $affiliateA->getKey(),
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'currency' => 'USD',
        'program_id' => (string) $programA->getKey(),
        'occurred_at' => CarbonImmutable::now()->subHour()->toIso8601String(),
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => (string) $ownerA->getKey(),
    ];
    fourthAuditBindSource([$row]);
    $reconciliation = app(ConversionReconciliation::class);
    expect($reconciliation->run())->toBe(1);
    $discrepancy = AffiliateReconciliationDiscrepancy::query()->withoutOwnerScope()->firstOrFail();

    $wrongOwnerRow = array_merge($row, [
        'program_id' => (string) $programB->getKey(),
        'owner_type' => $ownerB->getMorphClass(),
        'owner_id' => (string) $ownerB->getKey(),
        'affiliate_id' => (string) $affiliateB->getKey(),
    ]);
    fourthAuditBindSource([$wrongOwnerRow]);
    $reconciliation = app(ConversionReconciliation::class);

    $resolution = OwnerContext::withOwner($ownerA, fn (): array => $reconciliation->resolve((string) $discrepancy->getKey()));

    expect($resolution['action'])->toBe('unresolved')
        ->and($discrepancy->fresh()->status)->toBe('open')
        ->and($conversionB->fresh()->commission_minor)->toBe(1000)
        ->and(AffiliateConversion::query()->withoutOwnerScope()->where('external_reference', 'SHARED-RECON-REF')->count())->toBe(1);
});

test('reconciliation evidence claims must be corroborated for the exact event claimant and scope', function (): void {
    $program = fourthAuditProgram('claim-recon');
    $affiliate = fourthAuditAffiliate('CLAIM-RECON');
    $reference = 'CLAIM-RECON-1';
    $row = [
        'external_reference' => $reference,
        'affiliate_id' => (string) $affiliate->getKey(),
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'currency' => 'USD',
        'program_id' => (string) $program->getKey(),
        'occurred_at' => CarbonImmutable::now()->subDay()->toIso8601String(),
        'event_type' => 'purchase',
        'claimant_reference' => 'customer-1',
        'scope_reference' => 'merchant-1',
    ];
    fourthAuditBindSource([$row]);
    $reconciliation = app(ConversionReconciliation::class);
    expect($reconciliation->run())->toBe(1);
    $discrepancy = AffiliateReconciliationDiscrepancy::query()->firstOrFail();

    $actor = 'customer-1';
    $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
    $access->shouldReceive('actorReference')->andReturnUsing(static function () use (&$actor): string {
        return $actor;
    });
    app()->instance(ConversionEvidenceClaimAccess::class, $access);
    $verifier = Mockery::mock(MerchantEventEvidenceVerifier::class);
    $verifier->shouldReceive('verify')->andReturnUsing(static function (string $scope, string $external, string $eventType): VerifiedMerchantEvent {
        return new VerifiedMerchantEvent('provider', 'provider-' . $external, $scope, $external, $eventType, 10000, 'USD', CarbonImmutable::now()->subDay(), null);
    });
    app()->instance(MerchantEventEvidenceVerifier::class, $verifier);

    $claims = app(ConversionEvidenceClaims::class);
    $deadline = CarbonImmutable::now()->addDay();

    OwnerContext::withOwner(null, function () use ($claims, $deadline, &$actor): string {
        $unrelated = $claims->submit('merchant-1', 'OTHER-EVENT', 'purchase', 10000, 'USD', 'receipt-unrelated', 'sub-unrelated', $deadline);
        $actor = 'reviewer';
        $claims->transition('merchant-1', (string) $unrelated->id, ConversionEvidenceClaimAction::Corroborate, 'review-unrelated', 1, reasonCode: 'verified', appealDeadline: $deadline);

        return (string) $unrelated->id;
    });
    $unrelatedId = OwnerContext::withOwner(null, fn (): string => (string) ConversionEvidenceClaim::query()->withoutOwnerScope()->where('external_reference', 'OTHER-EVENT')->sole()->id);
    expect($reconciliation->resolve((string) $discrepancy->getKey(), $unrelatedId)['action'])->toBe('unresolved');

    $actor = 'customer-2';
    $otherClaimant = OwnerContext::withOwner(null, function () use ($claims, $reference, $deadline, &$actor): string {
        $claim = $claims->submit('merchant-1', $reference, 'purchase', 10000, 'USD', 'receipt-c2', 'sub-c2', $deadline);
        $actor = 'reviewer';
        $claims->transition('merchant-1', (string) $claim->id, ConversionEvidenceClaimAction::Corroborate, 'review-c2', 1, reasonCode: 'verified', appealDeadline: $deadline);

        return (string) $claim->id;
    });
    expect($reconciliation->resolve((string) $discrepancy->getKey(), $otherClaimant)['action'])->toBe('unresolved');

    $actor = 'customer-1';
    $rejectedId = OwnerContext::withOwner(null, function () use ($claims, $reference, $deadline, &$actor): string {
        $claim = $claims->submit('merchant-1', $reference, 'purchase', 10000, 'USD', 'receipt-rej', 'sub-rej', $deadline);
        $actor = 'reviewer';
        $claims->transition('merchant-1', (string) $claim->id, ConversionEvidenceClaimAction::Reject, 'reject-claim', 1, reasonCode: 'invalid', appealDeadline: $deadline);

        return (string) $claim->id;
    });
    expect($reconciliation->resolve((string) $discrepancy->getKey(), $rejectedId)['action'])->toBe('unresolved');

    $actor = 'customer-1';
    $acceptedId = OwnerContext::withOwner(null, function () use ($claims, $reference, $deadline, &$actor): string {
        $claim = $claims->submit('merchant-1', $reference, 'purchase', 10000, 'USD', 'receipt-good', 'sub-good', $deadline);
        $actor = 'reviewer';
        $claims->transition('merchant-1', (string) $claim->id, ConversionEvidenceClaimAction::Corroborate, 'review-good', 1, reasonCode: 'verified', appealDeadline: $deadline);

        return (string) $claim->id;
    });
    $resolution = $reconciliation->resolve((string) $discrepancy->getKey(), $acceptedId);

    expect($resolution['action'])->toBe('created_conversion')
        ->and($discrepancy->fresh()->evidence_claim_id)->toBe($acceptedId);
});

test('canonical missing recovery uses frozen pricing and does not duplicate or reopen rejected events', function (): void {
    $program = fourthAuditProgram('canonical-recon', 1000);
    $versionId = app(ProgramPolicyAdministration::class)->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 500,
    ]);
    app(ProgramPolicyAdministration::class)->activate($versionId, CarbonImmutable::now()->subDays(2));
    $affiliate = fourthAuditAffiliate('CANON-RECON');
    $occurredAt = CarbonImmutable::now()->subDay()->toIso8601String();
    $baseRow = [
        'external_reference' => 'CANON-MISSING-1',
        'affiliate_id' => (string) $affiliate->getKey(),
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'currency' => 'USD',
        'program_id' => (string) $program->getKey(),
        'occurred_at' => $occurredAt,
    ];
    fourthAuditBindSource([$baseRow]);
    $reconciliation = app(ConversionReconciliation::class);
    expect($reconciliation->run())->toBe(1);
    $discrepancy = AffiliateReconciliationDiscrepancy::query()->firstOrFail();

    expect($reconciliation->resolve((string) $discrepancy->getKey())['action'])->toBe('unresolved')
        ->and(AffiliateConversion::query()->where('external_reference', 'CANON-MISSING-1')->count())->toBe(0);

    fourthAuditBindSource([array_merge($baseRow, ['commission_minor' => 500])]);
    $reconciliation = app(ConversionReconciliation::class);
    $created = $reconciliation->resolve((string) $discrepancy->getKey());

    expect($created['action'])->toBe('created_conversion')
        ->and(AffiliateConversion::query()->findOrFail($created['conversion_id'])->commission_minor)->toBe(500);

    $rejectedAffiliate = fourthAuditAffiliate('CANON-REJECT');
    $rejected = fourthAuditConversion($rejectedAffiliate, 'CANON-REJECTED-1', 1000, RejectedConversion::class);
    fourthAuditBindSource([[
        'external_reference' => 'CANON-REJECTED-1',
        'affiliate_id' => (string) $rejectedAffiliate->getKey(),
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'currency' => 'USD',
        'program_id' => (string) $program->getKey(),
        'occurred_at' => $rejected->occurred_at?->toIso8601String(),
    ]]);
    $reconciliation = app(ConversionReconciliation::class);
    $reconciliation->run();
    $rejectedDiscrepancy = AffiliateReconciliationDiscrepancy::query()
        ->where('external_reference', 'CANON-REJECTED-1')
        ->where('status', 'open')
        ->firstOrFail();

    expect($reconciliation->resolve((string) $rejectedDiscrepancy->getKey())['action'])->toBe('unresolved')
        ->and(AffiliateConversion::query()->where('external_reference', 'CANON-REJECTED-1')->count())->toBe(1)
        ->and($rejected->fresh()->status->equals(RejectedConversion::class))->toBeTrue();

    $nativeAffiliate = fourthAuditAffiliate('CANON-NATIVE');
    $nativeRow = [
        'external_reference' => 'CANON-NATIVE-1',
        'affiliate_id' => (string) $nativeAffiliate->getKey(),
        'value_minor' => 10000,
        'commission_minor' => 500,
        'currency' => 'USD',
        'program_id' => (string) $program->getKey(),
        'occurred_at' => $occurredAt,
    ];
    fourthAuditBindSource([$nativeRow]);
    $reconciliation = app(ConversionReconciliation::class);
    $reconciliation->run();
    $nativeDiscrepancy = AffiliateReconciliationDiscrepancy::query()->where('external_reference', 'CANON-NATIVE-1')->where('status', 'open')->firstOrFail();
    $cart = app('cart')->getCurrentCart();
    app(CartConversionRecording::class)->record($cart, [
        'affiliate_id' => (string) $nativeAffiliate->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => 'CANON-NATIVE-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
        'occurred_at' => CarbonImmutable::parse($occurredAt),
    ]);
    $nativeResolution = $reconciliation->resolve((string) $nativeDiscrepancy->getKey());

    expect($nativeResolution['action'])->toBe('already_exists')
        ->and(AffiliateConversion::query()->where('external_reference', 'CANON-NATIVE-1')->count())->toBe(1);
});

test('reconciliation corrects value-only mismatches and exact refund evidence with new versions', function (): void {
    $program = fourthAuditProgram('value-refund');
    $affiliate = fourthAuditAffiliate('VALUE-REFUND');
    $occurredAt = CarbonImmutable::now()->subDay()->toIso8601String();
    $conversion = fourthAuditConversion($affiliate, 'VALUE-ONLY-1');
    $baseRow = [
        'external_reference' => 'VALUE-ONLY-1',
        'affiliate_id' => (string) $affiliate->getKey(),
        'value_minor' => 9000,
        'commission_minor' => 1000,
        'currency' => 'USD',
        'occurred_at' => $occurredAt,
    ];
    fourthAuditBindSource([$baseRow]);
    $reconciliation = app(ConversionReconciliation::class);
    expect($reconciliation->run())->toBe(1);
    $valueDiscrepancy = AffiliateReconciliationDiscrepancy::query()->where('kind', 'incorrect_amount')->sole();
    $valueResolution = $reconciliation->resolve((string) $valueDiscrepancy->getKey());
    $valueAdjustment = AffiliateConversion::query()->withoutOwnerScope()->findOrFail($valueResolution['adjustment_id']);

    expect($valueResolution['action'])->toBe('created_adjustment')
        ->and((int) $valueAdjustment->value_minor)->toBe(-1000)
        ->and((int) $valueAdjustment->commission_minor)->toBe(0)
        ->and($reconciliation->run())->toBe(0)
        ->and($conversion->fresh()->value_minor)->toBe(10000);

    $refundAffiliate = fourthAuditAffiliate('REFUND-EXACT');
    $refundConversion = fourthAuditConversion($refundAffiliate, 'REFUND-EXACT-1', 1000);
    fourthAuditConversion($refundAffiliate, 'REFUND-EXACT-1', 0, ApprovedConversion::class, [
        'parent_conversion_id' => (string) $refundConversion->getKey(),
        'conversion_type' => 'adjustment',
        'commission_minor' => 200,
        'value_minor' => 2000,
        'subtotal_minor' => 2000,
    ]);
    $refundRow = [
        'external_reference' => 'REFUND-EXACT-1',
        'affiliate_id' => (string) $refundAffiliate->getKey(),
        'value_minor' => 12000,
        'commission_minor' => 1200,
        'currency' => 'USD',
        'occurred_at' => $occurredAt,
        'refunded_value_minor' => 4000,
        'refunded_commission_minor' => 400,
    ];
    fourthAuditBindSource([$refundRow]);
    $reconciliation = app(ConversionReconciliation::class);
    expect($reconciliation->run())->toBe(1);
    $refundDiscrepancy = AffiliateReconciliationDiscrepancy::query()->where('kind', 'missing_refund_reversal')->where('status', 'open')->sole();
    $firstRefund = $reconciliation->resolve((string) $refundDiscrepancy->getKey());
    $firstAdjustment = AffiliateConversion::query()->withoutOwnerScope()->findOrFail($firstRefund['adjustment_id']);

    expect((int) $firstAdjustment->commission_minor)->toBe(-400)
        ->and((int) $firstAdjustment->value_minor)->toBe(-4000)
        ->and($reconciliation->run())->toBe(0);

    fourthAuditBindSource([array_merge($refundRow, [
        'refunded_value_minor' => 7000,
        'refunded_commission_minor' => 700,
    ])]);
    $reconciliation = app(ConversionReconciliation::class);
    expect($reconciliation->run())->toBe(1);
    $successive = AffiliateReconciliationDiscrepancy::query()->where('kind', 'missing_refund_reversal')->where('status', 'open')->sole();
    $secondRefund = $reconciliation->resolve((string) $successive->getKey());
    $secondAdjustment = AffiliateConversion::query()->withoutOwnerScope()->findOrFail($secondRefund['adjustment_id']);

    expect((int) $secondAdjustment->commission_minor)->toBe(-300)
        ->and((int) $secondAdjustment->value_minor)->toBe(-3000)
        ->and(AffiliateReconciliationDiscrepancy::query()->where('kind', 'missing_refund_reversal')->count())->toBe(2)
        ->and($reconciliation->run())->toBe(0);
});

test('a resolved reconciliation discrepancy records a new open episode after a later mismatch', function (): void {
    $program = fourthAuditProgram('reopen-recon');
    $affiliate = fourthAuditAffiliate('REOPEN-RECON');
    $row = [
        'external_reference' => 'REOPEN-1',
        'affiliate_id' => (string) $affiliate->getKey(),
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'currency' => 'USD',
        'program_id' => (string) $program->getKey(),
        'occurred_at' => CarbonImmutable::now()->subDay()->toIso8601String(),
    ];
    fourthAuditBindSource([$row]);
    $reconciliation = app(ConversionReconciliation::class);
    expect($reconciliation->run())->toBe(1);
    $first = AffiliateReconciliationDiscrepancy::query()->firstOrFail();
    $resolution = $reconciliation->resolve((string) $first->getKey());
    expect($resolution['action'])->toBe('created_conversion');

    $created = AffiliateConversion::query()->findOrFail($resolution['conversion_id']);
    $created->forceFill(['status' => RejectedConversion::class, 'rejected_at' => CarbonImmutable::now()])->save();

    expect($reconciliation->run())->toBe(1)
        ->and(AffiliateReconciliationDiscrepancy::query()->where('kind', 'missing_conversion')->count())->toBe(2)
        ->and(AffiliateReconciliationDiscrepancy::query()->where('status', 'open')->count())->toBe(1)
        ->and($first->fresh()->status)->toBe('resolved');
});
