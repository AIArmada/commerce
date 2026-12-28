<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramEligibilityReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramEnrollment;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPortalReader;
use AIArmada\Affiliates\Features\Programs\EntryPoints\Http\ProgramMembershipController;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Queries\ProgramEligibilityQuery;
use AIArmada\Affiliates\Features\Reporting\Api\CohortApi;
use AIArmada\Affiliates\Features\Reporting\Api\DailyStatsWriter;
use AIArmada\Affiliates\Features\Reporting\Models\AffiliateDailyStat;
use AIArmada\Affiliates\Features\Support\Api\SupportTicketApi;
use AIArmada\Affiliates\Features\Support\Models\AffiliateSupportMessage;
use AIArmada\Affiliates\Features\Support\Models\AffiliateSupportTicket;
use AIArmada\Affiliates\Features\Support\Policies\AffiliateSupportTicketPolicy;
use AIArmada\Affiliates\Features\Upline\Api\RankAdministration;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateRank;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

function auditD26User(): User
{
    return User::factory()->create();
}

function auditD26Affiliate(?string $code = null): Affiliate
{
    return Affiliate::create([
        'code' => $code ?? 'D26-' . Str::upper(Str::random(8)),
        'name' => 'D26 Affiliate',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function auditD26Program(array $attributes = []): AffiliateProgram
{
    return AffiliateProgram::create(array_merge([
        'name' => 'D26 Program',
        'slug' => 'd26-program-' . Str::lower(Str::random(8)),
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'requires_approval' => false,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => 1000,
        'cookie_lifetime_days' => 30,
        'currency' => 'USD',
    ], $attributes));
}

function auditD26Conversion(Affiliate $affiliate, ?string $programId, int $valueMinor, string $reference): AffiliateConversion
{
    return AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'affiliate_program_id' => $programId,
        'external_reference' => $reference,
        'value_minor' => $valueMinor,
        'commission_minor' => (int) ($valueMinor / 10),
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::now(),
    ]);
}

final class AuditD26OwnerResolver implements OwnerResolverInterface
{
    public function __construct(public ?User $owner) {}

    public function resolve(): ?RecordReference
    {
        return $this->owner === null ? null : EloquentRecordReference::fromModel($this->owner);
    }
}

test('program eligibility thresholds are scoped to the evaluated program', function (): void {
    $affiliate = auditD26Affiliate();
    $programA = auditD26Program();
    $programB = auditD26Program(['eligibility_rules' => ['min_conversions' => 1, 'min_revenue' => 5000, 'min_revenue_currency' => 'USD']]);

    auditD26Conversion($affiliate, (string) $programA->getKey(), 10000, 'D26-ELIG-A-' . Str::uuid());

    expect(app(ProgramEligibilityReader::class)->canJoin((string) $affiliate->getKey(), (string) $programA->getKey()))->toBeTrue()
        ->and(app(ProgramEligibilityReader::class)->canJoin((string) $affiliate->getKey(), (string) $programB->getKey()))->toBeFalse();

    auditD26Conversion($affiliate, (string) $programB->getKey(), 6000, 'D26-ELIG-B-' . Str::uuid());

    expect(app(ProgramEligibilityReader::class)->canJoin((string) $affiliate->getKey(), (string) $programB->getKey()))->toBeTrue();
});

test('program eligibility unassociated volume respects include_global', function (): void {
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);

    $owner = auditD26User();
    $affiliate = OwnerContext::withOwner($owner, fn (): Affiliate => auditD26Affiliate());
    $program = OwnerContext::withOwner($owner, fn (): AffiliateProgram => auditD26Program([
        'eligibility_rules' => ['min_conversions' => 1, 'min_revenue' => 5000, 'min_revenue_currency' => 'USD'],
    ]));

    OwnerContext::withOwner(null, fn (): AffiliateConversion => auditD26Conversion(
        $affiliate,
        null,
        10000,
        'D26-GLOBAL-' . Str::uuid(),
    ));

    $reader = app(ProgramEligibilityReader::class);

    expect(OwnerContext::withOwner($owner, fn (): bool => $reader->canJoin(
        (string) $affiliate->getKey(),
        (string) $program->getKey(),
    )))->toBeFalse();

    config(['affiliates.owner.include_global' => true]);

    expect(OwnerContext::withOwner($owner, fn (): bool => $reader->canJoin(
        (string) $affiliate->getKey(),
        (string) $program->getKey(),
    )))->toBeTrue();
});

test('program eligibility queries unassociated volume once across programs', function (): void {
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);

    $owner = auditD26User();
    $affiliate = OwnerContext::withOwner($owner, fn (): Affiliate => auditD26Affiliate());
    $programA = OwnerContext::withOwner($owner, fn (): AffiliateProgram => auditD26Program([
        'eligibility_rules' => ['min_conversions' => 1],
    ]));
    $programB = OwnerContext::withOwner($owner, fn (): AffiliateProgram => auditD26Program([
        'eligibility_rules' => ['min_conversions' => 1],
    ]));
    $profile = OwnerContext::withOwner($owner, fn () => app(AffiliateProfileReader::class)->find(
        (string) $affiliate->getKey(),
        spl_object_id((new AffiliateProgramMembership)->getConnection()),
    ));

    if ($profile === null) {
        throw new RuntimeException('Expected affiliate profile.');
    }

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $eligible = OwnerContext::withOwner($owner, fn (): array => app(ProgramEligibilityQuery::class)->eligibleIds(
            $profile,
            [$programA, $programB],
        ));
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $unassociatedQueries = array_filter(
        $queries,
        static fn (array $query): bool => str_contains((string) $query['query'], '"affiliate_program_id" is null')
            && str_contains((string) $query['query'], '"affiliate_attribution_id" is null'),
    );

    expect($eligible)->toBe([])
        ->and($unassociatedQueries)->toHaveCount(1);
});

test('delegated cross-owner and global program policies resolve for authorized callers', function (): void {
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);

    $merchant = auditD26User();
    $creator = auditD26User();
    $stranger = auditD26User();
    $admin = app(ProgramPolicyAdministration::class);

    $program = OwnerContext::withOwner($merchant, fn (): AffiliateProgram => auditD26Program([
        'name' => 'D26 Delegated Program',
        'visibility' => ProgramVisibility::Private,
    ]));
    $affiliate = OwnerContext::withOwner($creator, fn (): Affiliate => auditD26Affiliate());
    $versionId = OwnerContext::withOwner($merchant, fn (): string => $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2500,
    ]));

    OwnerContext::withOwner($merchant, function () use ($admin, $versionId): void {
        $admin->activate($versionId, CarbonImmutable::now()->subDay());
    });

    $scope = new ProgramParticipationScope('d26-site', 'd26-offer', 'd26-operator');
    OwnerContext::withOwner($merchant, fn (): string => app(ProgramParticipationAdministration::class)->issue(
        (string) $program->getKey(),
        (string) $affiliate->getKey(),
        $scope,
    ));

    $membership = OwnerContext::withOwner($creator, fn () => app(ProgramEnrollment::class)->join(
        (string) $affiliate->getKey(),
        (string) $program->getKey(),
        $scope,
    ));

    $reader = app(ProgramPolicyReader::class);
    $at = CarbonImmutable::now();

    expect($membership->active)->toBeTrue()
        ->and(OwnerContext::withOwner($creator, fn (): ?string => $reader->effectiveAt((string) $program->getKey(), $at)?->id))->toBe($versionId)
        ->and(OwnerContext::withOwner($creator, fn (): ?string => $reader->snapshotById($versionId)?->id))->toBe($versionId)
        ->and(OwnerContext::withOwner($stranger, fn (): ?string => $reader->effectiveAt((string) $program->getKey(), $at)?->id))->toBeNull();

    $globalProgram = OwnerContext::withOwner(null, fn (): AffiliateProgram => auditD26Program(['name' => 'D26 Global Program']));
    $globalVersionId = OwnerContext::withOwner(null, fn (): string => $admin->createDraft((string) $globalProgram->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1500,
    ]));

    OwnerContext::withOwner(null, function () use ($admin, $globalVersionId): void {
        $admin->activate($globalVersionId, CarbonImmutable::now()->subDay());
    });

    expect(OwnerContext::withOwner($creator, fn (): ?string => $reader->effectiveAt((string) $globalProgram->getKey(), $at)?->id))->toBe($globalVersionId);
});

test('rank creation requires an owner context and assigns the resolved owner', function (): void {
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => false,
    ]);

    $owner = auditD26User();
    $other = auditD26User();
    app()->instance(OwnerResolverInterface::class, new AuditD26OwnerResolver(null));
    $administration = app(RankAdministration::class);
    $data = [
        'name' => 'D26 Rank',
        'slug' => 'd26-rank-' . Str::lower(Str::random(8)),
        'level' => 1,
        'commission_rate_basis_points' => 1000,
    ];

    expect(fn (): string => $administration->create($data))->toThrow(NoCurrentOwnerException::class);

    app()->instance(OwnerResolverInterface::class, new AuditD26OwnerResolver($owner));
    $rankId = $administration->create($data);
    $rank = OwnerContext::withOwner($owner, fn (): AffiliateRank => AffiliateRank::query()->findOrFail($rankId));

    expect($rank->owner_type)->toBe($owner->getMorphClass())
        ->and((string) $rank->owner_id)->toBe((string) $owner->getKey())
        ->and(OwnerContext::withOwner($other, fn (): bool => AffiliateRank::query()->whereKey($rankId)->exists()))->toBeFalse();

    $globalData = array_merge($data, ['slug' => 'd26-rank-global-' . Str::lower(Str::random(8)), 'level' => 2]);
    $globalRankId = OwnerContext::withOwner(null, function () use ($administration, $globalData): string {
        return $administration->create($globalData);
    });
    $globalRank = AffiliateRank::query()->withoutGlobalScopes()->findOrFail($globalRankId);

    expect($globalRank->owner_type)->toBeNull()
        ->and($globalRank->owner_id)->toBeNull();
});

test('global program visibility respects include_global while tenant writes stay owner scoped', function (): void {
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => true,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);

    $owner = auditD26User();
    $affiliate = OwnerContext::withOwner($owner, fn (): Affiliate => auditD26Affiliate());
    $globalProgram = OwnerContext::withOwner(null, fn (): AffiliateProgram => auditD26Program(['name' => 'D26 Visible Global Program']));
    $portal = app(ProgramPortalReader::class);
    $memberships = app(ProgramMembershipReader::class);
    $eligibility = app(ProgramEligibilityReader::class);
    $controller = app(ProgramMembershipController::class);

    expect(OwnerContext::withOwner($owner, fn (): bool => $portal->programExists((string) $globalProgram->getKey())))->toBeTrue()
        ->and(OwnerContext::withOwner($owner, fn (): array => array_map(
            static fn ($program): string => $program->id,
            $portal->programs((string) $affiliate->getKey()),
        )))->toContain((string) $globalProgram->getKey())
        ->and(OwnerContext::withOwner($owner, fn (): bool => $memberships->programExists((string) $globalProgram->getKey())))->toBeTrue()
        ->and(OwnerContext::withOwner($owner, fn (): bool => $eligibility->canJoin((string) $affiliate->getKey(), (string) $globalProgram->getKey())))->toBeTrue()
        ->and(OwnerContext::withOwner($owner, fn (): int => $controller->join((string) $affiliate->code, (string) $globalProgram->getKey())->getStatusCode()))->toBe(201)
        ->and(fn (): mixed => OwnerContext::withOwner($owner, function () use ($globalProgram): void {
            app(ProgramAdministration::class)->update((string) $globalProgram->getKey(), ['name' => 'Changed']);
        }))->toThrow(AuthorizationException::class);

    config(['affiliates.owner.include_global' => false]);
    $otherOwner = auditD26User();
    $otherAffiliate = OwnerContext::withOwner($otherOwner, fn (): Affiliate => auditD26Affiliate());

    expect(OwnerContext::withOwner($otherOwner, fn (): bool => $portal->programExists((string) $globalProgram->getKey())))->toBeFalse()
        ->and(OwnerContext::withOwner($otherOwner, fn (): array => array_map(
            static fn ($program): string => $program->id,
            $portal->programs((string) $otherAffiliate->getKey()),
        )))->not->toContain((string) $globalProgram->getKey())
        ->and(OwnerContext::withOwner($otherOwner, fn (): bool => $memberships->programExists((string) $globalProgram->getKey())))->toBeFalse()
        ->and(OwnerContext::withOwner($otherOwner, fn (): bool => $eligibility->canJoin((string) $otherAffiliate->getKey(), (string) $globalProgram->getKey())))->toBeFalse()
        ->and(OwnerContext::withOwner($otherOwner, fn (): int => $controller->join((string) $otherAffiliate->code, (string) $globalProgram->getKey())->getStatusCode()))->toBe(404)
        ->and(fn (): mixed => OwnerContext::withOwner($otherOwner, fn (): mixed => app(ProgramEnrollment::class)->join((string) $otherAffiliate->getKey(), (string) $globalProgram->getKey())))->toThrow(AuthorizationException::class);
});

test('standalone staff support actions authorize through the default support ticket policy', function (): void {
    $affiliate = auditD26Affiliate();
    $api = app(SupportTicketApi::class);
    $ticketId = $api->open((string) $affiliate->getKey(), 'Support request', 'general', 'medium', 'Initial message');
    $staff = auditD26User();

    Auth::login($staff);

    $ticket = AffiliateSupportTicket::query()->findOrFail($ticketId);

    expect(Gate::getPolicyFor(AffiliateSupportTicket::class))->toBeInstanceOf(AffiliateSupportTicketPolicy::class)
        ->and(Gate::forUser($staff)->allows('update', $ticket))->toBeTrue();

    $messageId = $api->replyAsStaff($ticketId, (string) $staff->getKey(), 'Staff reply');
    $api->update($ticketId, (string) $affiliate->getKey(), 'Updated support request', 'general', 'high', 'pending');

    expect(AffiliateSupportMessage::query()->whereKey($messageId)->where('is_staff_reply', true)->exists())->toBeTrue()
        ->and($ticket->fresh()->subject)->toBe('Updated support request')
        ->and($ticket->fresh()->status)->toBe('pending');

    Auth::logout();

    expect(fn (): mixed => $api->update($ticketId, (string) $affiliate->getKey(), 'Guest update', 'general', 'high', 'pending'))
        ->toThrow(AuthorizationException::class);
});

test('daily stats aggregation batches grouped queries across affiliates', function (): void {
    $date = CarbonImmutable::now();
    $affiliateIds = [];
    $expectedRevenue = 0;

    for ($i = 1; $i <= 12; $i++) {
        $affiliate = auditD26Affiliate('D26-AGG-' . $i);
        $affiliateIds[] = (string) $affiliate->getKey();
        $value = 1000 * $i;
        $expectedRevenue += $value;

        auditD26Conversion($affiliate, null, $value, 'D26-AGG-' . $i . '-' . Str::uuid());
    }

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $count = app(DailyStatsWriter::class)->aggregate($date);
    } finally {
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
    }

    expect($count)->toBeGreaterThanOrEqual(12)
        ->and(count($queries))->toBeLessThan(30)
        ->and((int) AffiliateDailyStat::query()->where('date', $date->toDateString())->whereIn('affiliate_id', $affiliateIds)->sum('conversions'))->toBe(12)
        ->and((int) AffiliateDailyStat::query()->where('date', $date->toDateString())->whereIn('affiliate_id', $affiliateIds)->sum('revenue_cents'))->toBe($expectedRevenue);
});

test('cohort analysis chunks large affiliate id sets when aggregating conversions', function (): void {
    $table = (string) config('affiliates.database.tables.affiliates', 'affiliates');
    $rows = [];

    for ($i = 1; $i <= 501; $i++) {
        $rows[] = [
            'id' => (string) Str::uuid(),
            'code' => 'D26-COHORT-' . $i,
            'handle' => 'd26-cohort-' . $i,
            'name' => 'D26 Cohort ' . $i,
            'status' => 'active',
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'USD',
            'created_at' => '2024-01-10 12:00:00',
            'updated_at' => '2024-01-10 12:00:00',
        ];
    }

    DB::table($table)->insert($rows);

    $first = $rows[0];
    $last = $rows[500];

    foreach ([[$first, 10000, 1000], [$last, 20000, 2000]] as [$row, $value, $commission]) {
        AffiliateConversion::create([
            'affiliate_id' => $row['id'],
            'affiliate_code' => $row['code'],
            'external_reference' => 'D26-COHORT-REF-' . $row['code'],
            'value_minor' => $value,
            'commission_minor' => $commission,
            'commission_currency' => 'USD',
            'status' => ApprovedConversion::class,
            'occurred_at' => CarbonImmutable::parse('2024-01-15 12:00:00'),
        ]);
    }

    CarbonImmutable::setTestNow('2024-02-15 12:00:00');

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $result = app(CohortApi::class)->analyzeMonthly(
            CarbonImmutable::parse('2024-01-01'),
            CarbonImmutable::parse('2024-01-31'),
            3,
        );
    } finally {
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        CarbonImmutable::setTestNow();
    }

    $conversionQueries = array_values(array_filter(
        $queries,
        static fn (array $query): bool => str_contains($query['query'], 'affiliate_conversions'),
    ));
    $maxAffiliateBindings = 0;

    foreach ($conversionQueries as $query) {
        $uuids = array_filter($query['bindings'], static fn (mixed $binding): bool => is_string($binding) && Str::isUuid($binding));
        $maxAffiliateBindings = max($maxAffiliateBindings, count($uuids));
    }

    expect($result['2024-01']['total_affiliates'])->toBe(501)
        ->and($result['2024-01']['total_conversions'])->toBe(2)
        ->and($result['2024-01']['total_revenue'])->toBe(30000)
        ->and($result['2024-01']['total_commissions'])->toBe(3000)
        ->and($conversionQueries)->not->toBeEmpty()
        ->and(count($queries))->toBeLessThan(15)
        ->and($maxAffiliateBindings)->toBeLessThanOrEqual(500);
});
