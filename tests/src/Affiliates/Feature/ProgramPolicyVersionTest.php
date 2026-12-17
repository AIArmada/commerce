<?php

declare(strict_types=1);

use AIArmada\Affiliates\Data\AffiliateConversionData;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Exceptions\ProgramPolicyAcceptanceRequired;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicySnapshot;
use AIArmada\Affiliates\Features\Programs\Models\AffiliatePolicyAcceptance;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramParticipationGrant;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use AIArmada\Affiliates\Features\Programs\Support\ProgramParticipationContext;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;

function policyAffiliate(string $code): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => "Policy Test {$code}",
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function policyProgram(string $name): AffiliateProgram
{
    return AffiliateProgram::create([
        'name' => $name,
        'slug' => 'policy-' . $name,
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'USD',
    ]);
}

function recordPolicyConversion(Affiliate $affiliate, AffiliateProgram $program, string $reference, ?CarbonImmutable $occurredAt = null): ?AffiliateConversionData
{
    $cart = app('cart')->getCurrentCart();

    return app(CartConversionRecording::class)->record($cart, [
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => $reference,
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
        'occurred_at' => $occurredAt ?? CarbonImmutable::now(),
    ]);
}

test('active policy versions drive commission terms and stamp the conversion', function (): void {
    $affiliate = policyAffiliate('POLA01');
    $program = policyProgram('policy-a');

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2500,
    ]);
    $admin->activate($versionId, CarbonImmutable::parse('2026-01-01T00:00:00Z'));

    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::parse('2025-12-01T00:00:00Z'),
        'approved_at' => CarbonImmutable::parse('2025-12-02T00:00:00Z'),
    ]);

    $data = recordPolicyConversion($affiliate, $program, 'POL-A-001', CarbonImmutable::parse('2026-06-01T00:00:00Z'));

    expect($data)->not->toBeNull()
        ->and($data->commissionMinor)->toBe(2500);

    $conversion = AffiliateConversion::query()->findOrFail($data->id);

    expect($conversion->program_policy_version_id)->toBe($versionId);
});

test('conversions before the effective date keep the historical program terms', function (): void {
    $affiliate = policyAffiliate('POLA02');
    $program = policyProgram('policy-b');

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2500,
    ]);
    $admin->activate($versionId, CarbonImmutable::parse('2026-01-01T00:00:00Z'));

    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::parse('2025-01-01T00:00:00Z'),
        'approved_at' => CarbonImmutable::parse('2025-01-02T00:00:00Z'),
    ]);

    $data = recordPolicyConversion($affiliate, $program, 'POL-A-002', CarbonImmutable::parse('2025-06-01T00:00:00Z'));

    expect($data->commissionMinor)->toBe(1000)
        ->and(AffiliateConversion::query()->findOrFail($data->id)->program_policy_version_id)->toBeNull();
});

test('activating a new version supersedes the open version without rewriting history', function (): void {
    $program = policyProgram('policy-c');
    $admin = app(ProgramPolicyAdministration::class);

    $first = $admin->createDraft((string) $program->getKey(), ['commission_type' => 'percentage', 'commission_value' => 1500]);
    $admin->activate($first, CarbonImmutable::parse('2026-01-01T00:00:00Z'));

    $second = $admin->createDraft((string) $program->getKey(), ['commission_type' => 'percentage', 'commission_value' => 3000]);
    $admin->activate($second, CarbonImmutable::parse('2026-07-01T00:00:00Z'));

    $reader = app(ProgramPolicyReader::class);

    expect($reader->effectiveAt((string) $program->getKey(), CarbonImmutable::parse('2026-03-01T00:00:00Z'))?->id)->toBe($first)
        ->and($reader->effectiveAt((string) $program->getKey(), CarbonImmutable::parse('2026-08-01T00:00:00Z'))?->id)->toBe($second);
});

test('policies requiring acceptance block commission until the affiliate accepts', function (): void {
    $affiliate = policyAffiliate('POLA03');
    $program = policyProgram('policy-d');

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]);
    $admin->activate($versionId, CarbonImmutable::parse('2026-01-01T00:00:00Z'));

    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(30),
        'approved_at' => CarbonImmutable::now()->subDays(29),
    ]);

    expect(fn () => recordPolicyConversion($affiliate, $program, 'POL-A-003'))
        ->toThrow(ProgramPolicyAcceptanceRequired::class)
        ->and(AffiliateConversion::query()->where('external_reference', 'POL-A-003')->exists())->toBeFalse();

    try {
        recordPolicyConversion($affiliate, $program, 'POL-A-003B');
        expect(true)->toBeFalse();
    } catch (ProgramPolicyAcceptanceRequired $exception) {
        expect($exception->policyVersionId)->toBe($versionId)
            ->and($exception->affiliateId)->toBe((string) $affiliate->getKey())
            ->and($exception)->toBeInstanceOf(LogicException::class);
    }

    $admin->accept((string) $program->getKey(), $versionId, (string) $affiliate->getKey(), (string) $affiliate->getKey(), 'portal');

    $data = recordPolicyConversion($affiliate, $program, 'POL-A-004');

    expect($data->commissionMinor)->toBe(2000);
});

test('a scheduled successor does not prevent acceptance of currently effective terms', function (): void {
    $affiliate = policyAffiliate('POL-FUTURE');
    $program = policyProgram('policy-future');
    $programId = (string) $program->getKey();
    $affiliateId = (string) $affiliate->getKey();
    AffiliateProgramMembership::create([
        'affiliate_id' => $affiliateId,
        'program_id' => $programId,
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(30),
        'approved_at' => CarbonImmutable::now()->subDays(29),
    ]);
    $admin = app(ProgramPolicyAdministration::class);
    $first = $admin->createDraft($programId, ['commission_value' => 1000, 'require_acceptance' => true]);
    $admin->activate($first, CarbonImmutable::now()->subDay());
    $second = $admin->createDraft($programId, ['commission_value' => 2000, 'require_acceptance' => true]);
    $admin->activate($second, CarbonImmutable::now()->addDay());

    $admin->accept($programId, $first, $affiliateId, $affiliateId, 'portal');
    $admin->accept($programId, $second, $affiliateId, $affiliateId, 'portal');

    expect(app(ProgramPolicyReader::class)->effectiveAt($programId, CarbonImmutable::now())?->id)->toBe($first)
        ->and(recordPolicyConversion($affiliate, $program, 'POL-FUTURE-1')?->commissionMinor)->toBe(1000)
        ->and(recordPolicyConversion($affiliate, $program, 'POL-FUTURE-2', CarbonImmutable::now()->addDays(2))?->commissionMinor)->toBe(2000);
});

test('unpublished future drafts do not block publication and published terms cannot be rewritten', function (): void {
    $program = policyProgram('immutable-terms');
    $admin = app(ProgramPolicyAdministration::class);
    $programId = (string) $program->getKey();
    $start = CarbonImmutable::now()->subDay();
    $future = $admin->createDraft($programId, ['commission_value' => 3000, 'effective_from' => $start->addDays(5)->toIso8601String()]);
    $first = $admin->createDraft($programId, ['commission_value' => 1000]);
    $admin->activate($first, $start);

    $version = AffiliateProgramPolicyVersion::query()->findOrFail($first);
    expect(fn () => $version->fresh()->update(['maturity_days' => 99]))->toThrow(LogicException::class)
        ->and(fn () => $version->fresh()->update(['effective_from' => $start->subDay()]))->toThrow(LogicException::class)
        ->and(fn () => $version->fresh()->update(['effective_until' => $start->addHour()]))->toThrow(LogicException::class);

    $admin->activate($future, $start->addDays(5));

    expect($version->fresh()->status)->toBe('superseded')
        ->and(fn () => $version->fresh()->update(['commission_value' => 9999]))->toThrow(LogicException::class)
        ->and(fn () => $version->fresh()->update(['effective_until' => $start->addDays(7)]))->toThrow(LogicException::class)
        ->and(fn () => $version->fresh()->update(['status' => 'active']))->toThrow(LogicException::class);
});

test('managed commission calculation enforces policy acceptance only at commitment', function (): void {
    $affiliate = policyAffiliate('POLCALC1');
    $program = policyProgram('policy-calc');
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(30),
        'approved_at' => CarbonImmutable::now()->subDays(29),
    ]);

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]);
    $admin->activate($versionId, CarbonImmutable::now()->subDay());

    $calculation = app(CommissionRuleCalculation::class);
    $context = ['program_id' => (string) $program->getKey()];
    $occurredAt = CarbonImmutable::now();

    expect($calculation->quote((string) $affiliate->getKey(), 10000, $context, $occurredAt)->finalCommissionMinor)->toBe(2000)
        ->and(fn () => $calculation->calculate((string) $affiliate->getKey(), 10000, $context, $occurredAt))
        ->toThrow(ProgramPolicyAcceptanceRequired::class);

    CarbonImmutable::setTestNow($occurredAt->subHour());

    try {
        $admin->accept((string) $program->getKey(), $versionId, (string) $affiliate->getKey(), (string) $affiliate->getKey(), 'portal');
    } finally {
        CarbonImmutable::setTestNow(null);
    }

    expect($calculation->calculate((string) $affiliate->getKey(), 10000, $context, $occurredAt)->finalCommissionMinor)->toBe(2000);
});

test('late acceptance does not commit an earlier occurrence', function (): void {
    $affiliate = policyAffiliate('POLLATE1');
    $program = policyProgram('policy-late');
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(30),
        'approved_at' => CarbonImmutable::now()->subDays(29),
    ]);

    $occurredAt = CarbonImmutable::now()->subDay();

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]);
    $admin->activate($versionId, $occurredAt->subDay());

    CarbonImmutable::setTestNow($occurredAt->addHour());

    try {
        $admin->accept((string) $program->getKey(), $versionId, (string) $affiliate->getKey(), (string) $affiliate->getKey(), 'portal');
    } finally {
        CarbonImmutable::setTestNow(null);
    }

    $calculation = app(CommissionRuleCalculation::class);

    expect($calculation->quote((string) $affiliate->getKey(), 10000, [
        'program_id' => (string) $program->getKey(),
    ], $occurredAt)->finalCommissionMinor)->toBe(2000)
        ->and(fn () => $calculation->calculate((string) $affiliate->getKey(), 10000, [
            'program_id' => (string) $program->getKey(),
        ], $occurredAt))->toThrow(ProgramPolicyAcceptanceRequired::class);
});

test('explicit policy version references must belong to the program and be effective', function (): void {
    $affiliate = policyAffiliate('POLEXPL1');
    $program = policyProgram('policy-explicit');
    $otherProgram = policyProgram('policy-explicit-other');
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(30),
        'approved_at' => CarbonImmutable::now()->subDays(29),
    ]);

    $admin = app(ProgramPolicyAdministration::class);
    $foreignVersionId = $admin->createDraft((string) $otherProgram->getKey(), ['commission_value' => 1500]);
    $admin->activate($foreignVersionId, CarbonImmutable::now()->subDay());
    $draftVersionId = $admin->createDraft((string) $program->getKey(), ['commission_value' => 3000]);
    $futureVersionId = $admin->createDraft((string) $program->getKey(), ['commission_value' => 4000]);
    $admin->activate($futureVersionId, CarbonImmutable::now()->addDays(30));

    $calculation = app(CommissionRuleCalculation::class);
    $occurredAt = CarbonImmutable::now();

    foreach (['99999999-9999-9999-9999-999999999999' => 'nonexistent', $foreignVersionId => 'foreign', $draftVersionId => 'draft', $futureVersionId => 'future'] as $policyVersionId => $case) {
        foreach (['quote', 'calculate'] as $method) {
            expect(fn () => $calculation->{$method}((string) $affiliate->getKey(), 10000, [
                'program_id' => (string) $program->getKey(),
                'policy_version_id' => $policyVersionId,
            ], $occurredAt))->toThrow(LogicException::class);
        }
    }
});

test('inactive membership at the occurrence blocks commitment while recorded replays survive revocation', function (): void {
    $affiliate = policyAffiliate('POLTEMP1');
    $program = policyProgram('policy-temporal');
    $membership = AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(30),
        'approved_at' => CarbonImmutable::now()->subDays(29),
    ]);

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]);
    $admin->activate($versionId, CarbonImmutable::now()->subDay());
    $admin->accept((string) $program->getKey(), $versionId, (string) $affiliate->getKey(), (string) $affiliate->getKey(), 'portal');

    $occurredAt = CarbonImmutable::now();
    $first = recordPolicyConversion($affiliate, $program, 'POL-TEMPORAL-1', $occurredAt);

    expect($first)->not->toBeNull();

    $membership->forceFill(['expires_at' => CarbonImmutable::now()->subDay()])->save();

    $calculation = app(CommissionRuleCalculation::class);

    expect(fn () => $calculation->calculate((string) $affiliate->getKey(), 10000, [
        'program_id' => (string) $program->getKey(),
    ], CarbonImmutable::now()))->toThrow(ProgramPolicyAcceptanceRequired::class);

    $second = null;
    $secondThrew = false;

    try {
        $second = recordPolicyConversion($affiliate, $program, 'POL-TEMPORAL-2');
    } catch (ProgramPolicyAcceptanceRequired) {
        $secondThrew = true;
    }

    expect($secondThrew || $second === null)->toBeTrue()
        ->and(AffiliateConversion::query()->where('external_reference', 'POL-TEMPORAL-2')->exists())->toBeFalse();

    $replay = recordPolicyConversion($affiliate, $program, 'POL-TEMPORAL-1', $occurredAt);

    expect($replay?->id)->toBe($first->id);
});

test('calculation resolves the policy snapshot once for both decision and pricing', function (): void {
    $affiliate = policyAffiliate('POLONCE1');
    $program = policyProgram('policy-once');
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(30),
        'approved_at' => CarbonImmutable::now()->subDays(29),
    ]);

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]);
    $admin->activate($versionId, CarbonImmutable::now()->subDay());

    $realReader = app(ProgramPolicyReader::class);
    $spy = new class($realReader) implements ProgramPolicyReader
    {
        public int $effectiveCalls = 0;

        public function __construct(private ProgramPolicyReader $real) {}

        public function effectiveAt(string $programId, CarbonImmutable $at): ?ProgramPolicySnapshot
        {
            $this->effectiveCalls++;

            return $this->effectiveCalls === 1 ? null : $this->real->effectiveAt($programId, $at);
        }

        public function snapshotById(string $policyVersionId): ?ProgramPolicySnapshot
        {
            return $this->real->snapshotById($policyVersionId);
        }

        public function hasAccepted(string $affiliateId, string $policyVersionId, ?CarbonImmutable $at = null, ?ProgramParticipationScope $participation = null): bool
        {
            return $this->real->hasAccepted($affiliateId, $policyVersionId, $at, $participation);
        }
    };

    app()->instance(ProgramPolicyReader::class, $spy);

    $result = app(CommissionRuleCalculation::class)->calculate((string) $affiliate->getKey(), 10000, [
        'program_id' => (string) $program->getKey(),
    ], CarbonImmutable::now());

    expect($spy->effectiveCalls)->toBe(1)
        ->and($result->finalCommissionMinor)->toBe(1000);
});

test('malformed explicit policy version references are rejected instead of ignored', function (): void {
    $affiliate = policyAffiliate('POLMALF1');
    $program = policyProgram('policy-malformed');

    $calculation = app(CommissionRuleCalculation::class);

    foreach ([123, ['version'], '', '   '] as $malformed) {
        expect(fn () => $calculation->quote((string) $affiliate->getKey(), 10000, [
            'program_id' => (string) $program->getKey(),
            'policy_version_id' => $malformed,
        ], CarbonImmutable::now()))->toThrow(LogicException::class);
    }
});

test('policy acceptance rejects forged callers and ungranted delegated actors', function (): void {
    config(['affiliates.owner.enabled' => true, 'affiliates.owner.include_global' => false]);

    $merchant = User::factory()->create();
    $creator = User::factory()->create();
    $stranger = User::factory()->create();

    $affiliate = OwnerContext::withOwner($creator, fn (): Affiliate => Affiliate::forceCreate([
        'code' => 'POLFORGE1',
        'name' => 'Forged Acceptance Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
        'owner_type' => $creator->getMorphClass(),
        'owner_id' => $creator->getKey(),
    ]));

    $program = OwnerContext::withOwner($merchant, fn (): AffiliateProgram => AffiliateProgram::create([
        'name' => 'Forged Acceptance Program',
        'slug' => 'policy-forged',
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 2000,
        'currency' => 'USD',
        'requires_approval' => false,
        'owner_type' => $merchant->getMorphClass(),
        'owner_id' => $merchant->getKey(),
    ]));

    $grantId = OwnerContext::withOwner($merchant, fn (): string => app(ProgramParticipationAdministration::class)->issue(
        (string) $program->getKey(),
        (string) $affiliate->getKey(),
        new ProgramParticipationScope('site-1', 'offer-1', 'operator-1'),
    ));
    $grant = AffiliateProgramParticipationGrant::query()->withoutGlobalScopes()->whereKey($grantId)->firstOrFail();

    (new AffiliateProgramMembership)->getConnection()->transaction(function () use ($affiliate, $creator, $grant, $program): void {
        OwnerContext::withOwner($creator, fn () => app(ProgramParticipationContext::class)->within(
            $grant,
            fn () => AffiliateProgramMembership::forceCreate([
                'affiliate_id' => (string) $affiliate->getKey(),
                'program_id' => (string) $program->getKey(),
                'participation_grant_id' => $grant->id,
                'status' => MembershipStatus::Approved,
                'applied_at' => CarbonImmutable::now()->subDays(30),
                'approved_at' => CarbonImmutable::now()->subDays(29),
            ]),
        ));
    });

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = OwnerContext::withOwner($merchant, fn (): string => $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]));
    OwnerContext::withOwner($merchant, fn () => $admin->activate($versionId, CarbonImmutable::now()->subDay()));

    expect(fn () => OwnerContext::withOwner($stranger, fn () => $admin->accept(
        (string) $program->getKey(),
        $versionId,
        (string) $affiliate->getKey(),
        (string) $affiliate->getKey(),
        'portal',
    )))->toThrow(AuthorizationException::class)
        ->and(fn () => OwnerContext::withOwner($merchant, fn () => $admin->accept(
            (string) $program->getKey(),
            $versionId,
            (string) $affiliate->getKey(),
            (string) $affiliate->getKey(),
            'portal',
        )))->toThrow(AuthorizationException::class)
        ->and(AffiliatePolicyAcceptance::query()->withoutGlobalScopes()->where('affiliate_id', $affiliate->getKey())->exists())->toBeFalse();

    expect(fn () => OwnerContext::withOwner($creator, fn () => $admin->accept(
        (string) $program->getKey(),
        $versionId,
        (string) $affiliate->getKey(),
        (string) $affiliate->getKey(),
        'portal',
    )))->toThrow(AuthorizationException::class);

    OwnerContext::withOwner($creator, fn () => $admin->accept(
        (string) $program->getKey(),
        $versionId,
        (string) $affiliate->getKey(),
        (string) $affiliate->getKey(),
        'portal',
        new ProgramParticipationScope('site-1', 'offer-1', 'operator-1'),
    ));

    $scope = new ProgramParticipationScope('site-1', 'offer-1', 'operator-1');
    $reader = app(ProgramPolicyReader::class);
    $at = CarbonImmutable::now()->addMinute();

    expect(OwnerContext::withOwner($creator, fn (): bool => $reader->hasAccepted((string) $affiliate->getKey(), $versionId, $at, $scope)))->toBeTrue()
        ->and($reader->hasAccepted((string) $affiliate->getKey(), $versionId, $at, $scope))->toBeFalse()
        ->and(OwnerContext::withOwner($merchant, fn (): bool => $reader->hasAccepted((string) $affiliate->getKey(), $versionId, $at, $scope)))->toBeFalse()
        ->and($reader->hasAccepted((string) $affiliate->getKey(), $versionId, $at))->toBeFalse();

    expect(OwnerContext::withOwner($merchant, fn (): bool => app(ProgramParticipationAdministration::class)->revoke($grantId)))->toBeTrue();

    $replacementGrantId = OwnerContext::withOwner($merchant, fn (): string => app(ProgramParticipationAdministration::class)->issue(
        (string) $program->getKey(),
        (string) $affiliate->getKey(),
        $scope,
    ));

    expect($replacementGrantId)->not->toBe($grantId)
        ->and(OwnerContext::withOwner($creator, fn (): bool => $reader->hasAccepted((string) $affiliate->getKey(), $versionId, $at, $scope)))->toBeTrue();
});
