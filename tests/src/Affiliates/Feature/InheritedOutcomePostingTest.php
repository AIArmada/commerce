<?php

declare(strict_types=1);

use AIArmada\Affiliates\Data\AffiliateOutcomeDisposition;
use AIArmada\Affiliates\Data\AffiliateOutcomeResult;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkAdministration;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\OutcomePosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSeverity;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalStatus;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramEnrollment;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function inheritedOutcomeAffiliate(string $code, ?string $purpose = null): Affiliate
{
    return createTestAffiliate(array_filter([
        'code' => $code,
        'purpose' => $purpose,
    ], static fn ($value): bool => $value !== null));
}

function inheritedOutcomeLink(Affiliate $affiliate, ?string $programId = null): AffiliateLink
{
    return AffiliateLink::create(array_filter([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => $programId,
        'destination_url' => 'https://example.test/events',
        'tracking_url' => 'https://example.test/events',
    ], static fn ($value): bool => $value !== null));
}

function inheritedOutcomeAttribution(Affiliate $affiliate, AffiliateLink $link, CarbonImmutable $expiresAt, ?string $programId = null): AffiliateAttribution
{
    return AffiliateAttribution::create(array_filter([
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'affiliate_link_id' => (string) $link->getKey(),
        'affiliate_program_id' => $programId,
        'subject_type' => 'event',
        'subject_key' => 'event:inherited-outcome',
        'subject_instance' => 'default',
        'cookie_value' => 'inherited-outcome-' . Str::uuid(),
        'cart_instance' => 'default',
        'channel' => 'share',
        'origin' => 'share_link',
        'sharer_user_id' => (string) Str::uuid(),
        'expires_at' => $expiresAt,
        'first_seen_at' => $expiresAt->subDays(30),
        'last_referred_at' => $expiresAt->subDays(30),
        'last_seen_at' => $expiresAt->subDays(30),
    ], static fn ($value): bool => $value !== null));
}

/** @return array{affiliate: Affiliate, link: AffiliateLink, attribution: AffiliateAttribution, occurred_at: CarbonImmutable, expires_at: CarbonImmutable} */
function inheritedOutcomeFixture(string $code, ?string $purpose = null): array
{
    $affiliate = inheritedOutcomeAffiliate($code, $purpose);
    $occurredAt = CarbonImmutable::now()->startOfSecond();
    $expiresAt = $occurredAt->addDays(30);
    $link = inheritedOutcomeLink($affiliate);
    $attribution = inheritedOutcomeAttribution($affiliate, $link, $expiresAt);

    return [
        'affiliate' => $affiliate,
        'link' => $link,
        'attribution' => $attribution,
        'occurred_at' => $occurredAt,
        'expires_at' => $expiresAt,
    ];
}

function inheritedOutcomeSource(AffiliateAttribution $attribution, string $businessKey, CarbonImmutable $occurredAt, array $payload = []): AffiliateOutcomeResult
{
    return app(OutcomePosting::class)->post(
        attributionId: (string) $attribution->getKey(),
        conversionType: 'event_registration',
        businessKey: $businessKey,
        payload: array_merge([
            'dispatch_event' => false,
            'occurred_at' => $occurredAt,
            'approved_at' => $occurredAt,
            'status' => ApprovedConversion::class,
            'commission_currency' => 'MYR',
            'commission_minor' => 500,
            'subtotal_minor' => 10000,
            'value_minor' => 10000,
        ], $payload),
    );
}

function inheritedOutcomeChildPayload(CarbonImmutable $occurredAt, array $payload = []): array
{
    return array_merge([
        'dispatch_event' => false,
        'occurred_at' => $occurredAt,
        'approved_at' => $occurredAt,
        'status' => ApprovedConversion::class,
        'commission_currency' => 'MYR',
        'commission_minor' => 500,
        'subtotal_minor' => 10000,
        'value_minor' => 10000,
        'subject_type' => 'event',
        'subject_key' => 'event:inherited-outcome:checkin',
        'subject_instance' => 'default',
    ], $payload);
}

function inheritedOutcomeWithOwnerConfig(Closure $callback): void
{
    $previousOwnerEnabled = config('affiliates.owner.enabled');
    $previousIncludeGlobal = config('affiliates.owner.include_global');
    $previousAutoAssign = config('affiliates.owner.auto_assign_on_create');

    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);

    try {
        $callback();
    } finally {
        config([
            'affiliates.owner.enabled' => $previousOwnerEnabled,
            'affiliates.owner.include_global' => $previousIncludeGlobal,
            'affiliates.owner.auto_assign_on_create' => $previousAutoAssign,
        ]);
    }
}

/** @return array{creator: User, merchant: User, affiliate: Affiliate, program: AffiliateProgram, grant_id: string, link: AffiliateLink} */
function inheritedOutcomeDelegatedFixture(): array
{
    $suffix = Str::lower(Str::random(8));
    $creator = User::query()->create([
        'name' => 'Delegated Inherited Creator',
        'email' => 'delegated-inherited-creator-' . $suffix . '@example.test',
        'password' => 'secret',
    ]);
    $merchant = User::query()->create([
        'name' => 'Delegated Inherited Merchant',
        'email' => 'delegated-inherited-merchant-' . $suffix . '@example.test',
        'password' => 'secret',
    ]);
    $affiliate = OwnerContext::withOwner($creator, fn (): Affiliate => Affiliate::create([
        'code' => 'INH-DELEG-' . Str::upper(Str::random(6)),
        'name' => 'Delegated Inherited Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]));
    $program = OwnerContext::withOwner($merchant, fn (): AffiliateProgram => AffiliateProgram::create([
        'name' => 'Delegated Inherited Program ' . Str::uuid(),
        'slug' => 'delegated-inherited-program-' . Str::uuid(),
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
        'default_commission_rate_basis_points' => 1000,
        'commission_type' => CommissionType::Percentage,
        'cookie_lifetime_days' => 30,
    ]));

    $scope = new ProgramParticipationScope('merchant-site', 'commercial-offer', 'affiliate-ledger');
    $grants = app(ProgramParticipationAdministration::class);
    $grantId = OwnerContext::withOwner($merchant, fn (): string => $grants->issue((string) $program->getKey(), (string) $affiliate->getKey(), $scope));

    OwnerContext::withOwner($creator, fn () => app(ProgramEnrollment::class)->join((string) $affiliate->getKey(), (string) $program->getKey(), $scope));

    expect(OwnerContext::withOwner($merchant, fn (): bool => $grants->review($grantId, true)))->toBeTrue();

    $linkData = OwnerContext::withOwner($creator, fn () => app(TrackingLinkAdministration::class)->createForExternalReferral(
        (string) $affiliate->getKey(),
        'https://merchant.example/offer',
        'merchant.example',
        'an_ref',
        ['program_id' => (string) $program->getKey()],
        $grantId,
    ));

    $link = AffiliateLink::query()->withoutGlobalScope('affiliate_owner')->whereKey($linkData->id)->firstOrFail();

    return [
        'creator' => $creator,
        'merchant' => $merchant,
        'affiliate' => $affiliate,
        'program' => $program,
        'grant_id' => $grantId,
        'link' => $link,
    ];
}

test('inherited outcome succeeds after attribution expiry and link deactivation and replays', function (): void {
    $fixture = inheritedOutcomeFixture('INH-EXPIRED', 'host_internal_only');
    $sourceKey = 'inherited-outcome:registration:' . Str::uuid();
    $childKey = 'inherited-outcome:checkin:' . Str::uuid();
    $childAt = $fixture['occurred_at']->addDays(31);

    $source = inheritedOutcomeSource($fixture['attribution'], $sourceKey, $fixture['occurred_at']);

    expect($source->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and((int) $source->conversion?->commissionMinor)->toBe(0);

    $fixture['link']->update(['deactivated_at' => CarbonImmutable::now()]);

    $child = app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: $childKey,
        payload: inheritedOutcomeChildPayload($childAt),
    );

    $stored = AffiliateConversion::query()->findOrFail($child->conversion?->id);

    expect($child->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and($stored->affiliate_id)->toBe((string) $fixture['affiliate']->getKey())
        ->and($stored->affiliate_attribution_id)->toBe((string) $fixture['attribution']->getKey())
        ->and($stored->affiliate_link_id)->toBe((string) $fixture['link']->getKey())
        ->and($stored->affiliate_program_id)->toBeNull()
        ->and((int) $stored->commission_minor)->toBe(0)
        ->and($stored->occurred_at?->getTimestamp())->toBe($childAt->getTimestamp())
        ->and($stored->approved_at?->getTimestamp())->toBe($childAt->getTimestamp())
        ->and($stored->metadata['inherited_source_business_key'] ?? null)->toBe($sourceKey)
        ->and($stored->metadata['inherited_source_conversion_id'] ?? null)->toBe($source->conversion?->id);

    $replay = app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: $childKey,
        payload: inheritedOutcomeChildPayload($childAt->addDays(9)),
    );

    expect($replay->disposition)->toBe(AffiliateOutcomeDisposition::Replayed)
        ->and($replay->conversion?->id)->toBe($child->conversion?->id)
        ->and(AffiliateConversion::query()->count())->toBe(2)
        ->and(AffiliateConversion::query()->findOrFail($child->conversion?->id)->occurred_at?->getTimestamp())->toBe($childAt->getTimestamp());
});

test('direct outcome remains rejected at expiry while inherited outcome from the same source succeeds', function (): void {
    $fixture = inheritedOutcomeFixture('INH-DIRECT');
    $sourceKey = 'inherited-outcome:registration:' . Str::uuid();
    $childAt = $fixture['expires_at']->addDay();

    inheritedOutcomeSource($fixture['attribution'], $sourceKey, $fixture['occurred_at']);

    expect(fn () => app(OutcomePosting::class)->post(
        attributionId: (string) $fixture['attribution']->getKey(),
        conversionType: 'event_checkin',
        businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
        payload: inheritedOutcomeChildPayload($fixture['expires_at']),
    ))->toThrow(InvalidArgumentException::class, 'expired')
        ->and(AffiliateConversion::query()->count())->toBe(1);

    $child = app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
        payload: inheritedOutcomeChildPayload($childAt),
    );

    expect($child->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and((int) $child->conversion?->commissionMinor)->toBe(500)
        ->and(AffiliateConversion::query()->count())->toBe(2);
});

test('inherited outcome rejects a source that occurred after attribution expiry', function (): void {
    $fixture = inheritedOutcomeFixture('INH-SOURCE-EXPIRY');
    $sourceKey = 'inherited-outcome:registration:' . Str::uuid();

    inheritedOutcomeSource($fixture['attribution'], $sourceKey, $fixture['occurred_at']);

    AffiliateAttribution::query()->whereKey($fixture['attribution']->getKey())
        ->update(['expires_at' => $fixture['occurred_at']->subDay()]);

    expect(fn () => app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
        payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDays(31)),
    ))->toThrow(InvalidArgumentException::class, 'source occurred after attribution expiry')
        ->and(AffiliateConversion::query()->count())->toBe(1);
});

test('inherited outcome rejects rejected and reversed sources', function (string $status): void {
    $fixture = inheritedOutcomeFixture('INH-' . Str::upper(Str::random(6)));
    $sourceKey = 'inherited-outcome:registration:' . Str::uuid();

    $source = inheritedOutcomeSource($fixture['attribution'], $sourceKey, $fixture['occurred_at']);
    AffiliateConversion::query()->findOrFail($source->conversion?->id)->update(['status' => $status]);

    expect(fn () => app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
        payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDays(31)),
    ))->toThrow(InvalidArgumentException::class, 'disqualified')
        ->and(AffiliateConversion::query()->count())->toBe(1);
})->with([
    'rejected' => [RejectedConversion::class],
    'reversed' => [ReversedConversion::class],
]);

test('inherited outcome rejects a confirmed fraud source', function (): void {
    $fixture = inheritedOutcomeFixture('INH-FRAUD');
    $sourceKey = 'inherited-outcome:registration:' . Str::uuid();

    $source = inheritedOutcomeSource($fixture['attribution'], $sourceKey, $fixture['occurred_at']);

    AffiliateFraudSignal::create([
        'affiliate_id' => (string) $fixture['affiliate']->getKey(),
        'conversion_id' => $source->conversion?->id,
        'rule_code' => 'INHERITED_SOURCE_FRAUD',
        'risk_points' => 100,
        'severity' => FraudSeverity::High,
        'description' => 'Confirmed fraud on the source outcome',
        'status' => FraudSignalStatus::Confirmed,
        'detected_at' => CarbonImmutable::now(),
    ]);

    expect(fn () => app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
        payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDays(31)),
    ))->toThrow(InvalidArgumentException::class, 'disqualified')
        ->and(AffiliateConversion::query()->count())->toBe(1);
});

test('inherited outcome rejects a verified corrected source', function (): void {
    $fixture = inheritedOutcomeFixture('INH-CORRECTED');
    $sourceKey = 'inherited-outcome:registration:' . Str::uuid();

    $source = inheritedOutcomeSource($fixture['attribution'], $sourceKey, $fixture['occurred_at']);
    $storedSource = AffiliateConversion::query()->findOrFail($source->conversion?->id);

    AffiliateConversion::create([
        'affiliate_id' => (string) $fixture['affiliate']->getKey(),
        'affiliate_code' => $fixture['affiliate']->code,
        'parent_conversion_id' => (string) $storedSource->getKey(),
        'verified_correction_key' => 'inherited-correction-' . Str::uuid(),
        'external_reference' => $storedSource->external_reference,
        'conversion_type' => 'adjustment',
        'event_type' => (string) $storedSource->event_type,
        'subtotal_minor' => 0,
        'value_minor' => 0,
        'commission_minor' => 0,
        'commission_currency' => $storedSource->commission_currency,
        'status' => PendingConversion::class,
        'occurred_at' => CarbonImmutable::now(),
    ]);

    expect(fn () => app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
        payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDays(31)),
    ))->toThrow(InvalidArgumentException::class, 'disqualified')
        ->and(AffiliateConversion::query()->whereNull('parent_conversion_id')->count())->toBe(1);
});

test('inherited outcome rejects a child occurrence before the source occurrence', function (): void {
    $fixture = inheritedOutcomeFixture('INH-BEFORE');
    $sourceKey = 'inherited-outcome:registration:' . Str::uuid();

    inheritedOutcomeSource($fixture['attribution'], $sourceKey, $fixture['occurred_at']);

    expect(fn () => app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
        payload: inheritedOutcomeChildPayload($fixture['occurred_at']->subHour()),
    ))->toThrow(InvalidArgumentException::class, 'must not precede')
        ->and(AffiliateConversion::query()->count())->toBe(1);
});

test('inherited outcome rejects mismatched caller references', function (): void {
    $fixture = inheritedOutcomeFixture('INH-MISMATCH');
    $otherAffiliate = inheritedOutcomeAffiliate('INH-MISMATCH-OTHER');
    $otherLink = inheritedOutcomeLink($otherAffiliate);
    $sourceKey = 'inherited-outcome:registration:' . Str::uuid();

    inheritedOutcomeSource($fixture['attribution'], $sourceKey, $fixture['occurred_at']);

    expect(fn () => app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
        payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDays(31)),
        provenance: ['affiliate_link_id' => (string) $otherLink->getKey()],
    ))->toThrow(InvalidArgumentException::class, 'must match the persisted attribution');

    expect(fn () => app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
        payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDays(31), [
            'affiliate_attribution_id' => (string) Str::uuid(),
        ]),
    ))->toThrow(InvalidArgumentException::class, 'must match the persisted source')
        ->and(AffiliateConversion::query()->count())->toBe(1);
});

test('inherited outcome rejects missing and unattributed sources', function (): void {
    $fixture = inheritedOutcomeFixture('INH-UNATTRIBUTED');
    $standaloneKey = 'inherited-outcome:standalone:' . Str::uuid();

    app(OutcomePosting::class)->post(
        null,
        'host_signal',
        $standaloneKey,
        ['dispatch_event' => false, 'occurred_at' => $fixture['occurred_at']],
        (string) $fixture['affiliate']->getKey(),
        ['subject_key' => 'subject:' . Str::uuid(), 'origin' => 'host_signal'],
    );

    expect(fn () => app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: 'inherited-outcome:missing:' . Str::uuid(),
        conversionType: 'event_checkin',
        businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
        payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDays(31)),
    ))->toThrow(InvalidArgumentException::class, 'source was not found');

    expect(fn () => app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $standaloneKey,
        conversionType: 'event_checkin',
        businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
        payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDays(31)),
    ))->toThrow(InvalidArgumentException::class, 'source was not found')
        ->and(AffiliateConversion::query()->count())->toBe(1);

    expect(fn () => app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $standaloneKey,
        conversionType: 'event_checkin',
        businessKey: $standaloneKey,
        payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDays(31)),
    ))->toThrow(InvalidArgumentException::class, 'must differ');
});

test('inherited outcome replay survives later source reversal', function (): void {
    $fixture = inheritedOutcomeFixture('INH-REPLAY-REVERSED');
    $sourceKey = 'inherited-outcome:registration:' . Str::uuid();
    $childKey = 'inherited-outcome:checkin:' . Str::uuid();
    $childAt = $fixture['occurred_at']->addDays(31);

    $source = inheritedOutcomeSource($fixture['attribution'], $sourceKey, $fixture['occurred_at']);
    $child = app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: $childKey,
        payload: inheritedOutcomeChildPayload($childAt),
    );

    AffiliateConversion::query()->findOrFail($source->conversion?->id)->update(['status' => ReversedConversion::class]);

    $replay = app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: $childKey,
        payload: inheritedOutcomeChildPayload($childAt->addDays(2)),
    );

    expect($child->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and($replay->disposition)->toBe(AffiliateOutcomeDisposition::Replayed)
        ->and($replay->conversion?->id)->toBe($child->conversion?->id)
        ->and(AffiliateConversion::query()->count())->toBe(2);
});

test('inherited outcome preserves the canonical program after expiry and link deactivation', function (): void {
    $affiliate = inheritedOutcomeAffiliate('INH-PROGRAM');
    $occurredAt = CarbonImmutable::now()->startOfSecond();
    $expiresAt = $occurredAt->addDays(30);
    $program = AffiliateProgram::create([
        'name' => 'Inherited Outcome Program ' . Str::uuid(),
        'slug' => 'inherited-outcome-program-' . Str::uuid(),
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'requires_approval' => false,
        'default_commission_rate_basis_points' => 1000,
        'commission_type' => CommissionType::Percentage,
        'cookie_lifetime_days' => 30,
    ]);
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => $occurredAt->subDays(3),
        'approved_at' => $occurredAt->subDays(2),
    ]);
    $link = inheritedOutcomeLink($affiliate, (string) $program->getKey());
    $attribution = inheritedOutcomeAttribution($affiliate, $link, $expiresAt, (string) $program->getKey());
    $sourceKey = 'inherited-outcome:registration:' . Str::uuid();

    $source = inheritedOutcomeSource($attribution, $sourceKey, $occurredAt);

    expect($source->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and($source->conversion?->affiliateProgramId)->toBe((string) $program->getKey());

    $link->update(['deactivated_at' => CarbonImmutable::now()]);

    $child = app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
        payload: inheritedOutcomeChildPayload($occurredAt->addDays(31)),
    );

    $stored = AffiliateConversion::query()->findOrFail($child->conversion?->id);

    expect($child->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and($stored->affiliate_program_id)->toBe((string) $program->getKey())
        ->and($stored->affiliate_link_id)->toBe((string) $link->getKey())
        ->and($stored->affiliate_attribution_id)->toBe((string) $attribution->getKey())
        ->and((int) $stored->commission_minor)->toBe(500);
});

test('inherited outcome rejects a cross-owner source and accepts it for its owner', function (): void {
    $previousOwnerEnabled = config('affiliates.owner.enabled');
    $previousIncludeGlobal = config('affiliates.owner.include_global');
    $previousAutoAssign = config('affiliates.owner.auto_assign_on_create');

    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);

    try {
        $ownerA = User::query()->create([
            'name' => 'Inherited Owner A',
            'email' => 'inherited-owner-a@example.test',
            'password' => 'secret',
        ]);
        $ownerB = User::query()->create([
            'name' => 'Inherited Owner B',
            'email' => 'inherited-owner-b@example.test',
            'password' => 'secret',
        ]);
        $occurredAt = CarbonImmutable::now()->startOfSecond();
        $expiresAt = $occurredAt->addDays(30);
        $sourceKey = 'inherited-outcome:registration:' . Str::uuid();
        $childKey = 'inherited-outcome:checkin:' . Str::uuid();
        $childAt = $occurredAt->addDays(31);

        OwnerContext::withOwner($ownerA, function () use ($ownerB, $occurredAt, $expiresAt, $sourceKey, $childKey, $childAt): void {
            $affiliate = Affiliate::create([
                'code' => 'INH-OWNER-A',
                'name' => 'Inherited Owner A Affiliate',
                'status' => Active::class,
                'commission_type' => 'percentage',
                'commission_rate' => 1000,
                'currency' => 'MYR',
            ]);
            $link = AffiliateLink::create([
                'affiliate_id' => (string) $affiliate->getKey(),
                'destination_url' => 'https://example.test/events',
                'tracking_url' => 'https://example.test/events',
            ]);
            $attribution = AffiliateAttribution::create([
                'affiliate_id' => (string) $affiliate->getKey(),
                'affiliate_code' => $affiliate->code,
                'affiliate_link_id' => (string) $link->getKey(),
                'subject_type' => 'event',
                'subject_key' => 'event:inherited-owner',
                'subject_instance' => 'default',
                'cookie_value' => 'inherited-owner-' . Str::uuid(),
                'cart_instance' => 'default',
                'expires_at' => $expiresAt,
                'first_seen_at' => $occurredAt,
                'last_referred_at' => $occurredAt,
                'last_seen_at' => $occurredAt,
            ]);

            inheritedOutcomeSource($attribution, $sourceKey, $occurredAt);

            OwnerContext::withOwner($ownerB, function () use ($sourceKey, $childKey, $childAt): void {
                expect(fn () => app(OutcomePosting::class)->postInherited(
                    sourceBusinessKey: $sourceKey,
                    conversionType: 'event_checkin',
                    businessKey: $childKey,
                    payload: inheritedOutcomeChildPayload($childAt),
                ))->toThrow(InvalidArgumentException::class, 'source was not found');
            });

            expect(AffiliateConversion::query()->count())->toBe(1);

            $child = app(OutcomePosting::class)->postInherited(
                sourceBusinessKey: $sourceKey,
                conversionType: 'event_checkin',
                businessKey: $childKey,
                payload: inheritedOutcomeChildPayload($childAt),
            );

            expect($child->disposition)->toBe(AffiliateOutcomeDisposition::Created)
                ->and(AffiliateConversion::query()->count())->toBe(2);
        });
    } finally {
        config([
            'affiliates.owner.enabled' => $previousOwnerEnabled,
            'affiliates.owner.include_global' => $previousIncludeGlobal,
            'affiliates.owner.auto_assign_on_create' => $previousAutoAssign,
        ]);
    }
});

test('inherited replay rejects a different source on the same attribution', function (): void {
    $fixture = inheritedOutcomeFixture('INH-TWO-SOURCES');
    $sourceKeyA = 'inherited-outcome:registration:' . Str::uuid();
    $sourceKeyB = 'inherited-outcome:registration:' . Str::uuid();
    $childKey = 'inherited-outcome:checkin:' . Str::uuid();
    $childAt = $fixture['occurred_at']->addDays(31);

    inheritedOutcomeSource($fixture['attribution'], $sourceKeyA, $fixture['occurred_at']);
    inheritedOutcomeSource($fixture['attribution'], $sourceKeyB, $fixture['occurred_at']->addHour());

    $child = app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKeyA,
        conversionType: 'event_checkin',
        businessKey: $childKey,
        payload: inheritedOutcomeChildPayload($childAt),
    );

    expect($child->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and(fn () => app(OutcomePosting::class)->postInherited(
            sourceBusinessKey: $sourceKeyB,
            conversionType: 'event_checkin',
            businessKey: $childKey,
            payload: inheritedOutcomeChildPayload($childAt),
        ))->toThrow(InvalidArgumentException::class, 'replay does not match')
        ->and(AffiliateConversion::query()->count())->toBe(3);

    $replay = app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKeyA,
        conversionType: 'event_checkin',
        businessKey: $childKey,
        payload: inheritedOutcomeChildPayload($childAt->addDay()),
    );

    expect($replay->disposition)->toBe(AffiliateOutcomeDisposition::Replayed)
        ->and($replay->conversion?->id)->toBe($child->conversion?->id)
        ->and(AffiliateConversion::query()->count())->toBe(3);
});

test('direct and inherited posting reject each others child on the same business key', function (): void {
    $fixture = inheritedOutcomeFixture('INH-COLLISION');
    $sourceKey = 'inherited-outcome:registration:' . Str::uuid();
    $inheritedChildKey = 'inherited-outcome:checkin:' . Str::uuid();
    $directChildKey = 'inherited-outcome:checkin:' . Str::uuid();
    $childAt = $fixture['occurred_at']->addDays(31);

    inheritedOutcomeSource($fixture['attribution'], $sourceKey, $fixture['occurred_at']);

    $inheritedChild = app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: $inheritedChildKey,
        payload: inheritedOutcomeChildPayload($childAt),
    );

    expect($inheritedChild->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and(fn () => app(OutcomePosting::class)->post(
            attributionId: (string) $fixture['attribution']->getKey(),
            conversionType: 'event_checkin',
            businessKey: $inheritedChildKey,
            payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDay()),
        ))->toThrow(InvalidArgumentException::class, 'cannot be replayed through direct posting')
        ->and(AffiliateConversion::query()->count())->toBe(2);

    $directChild = app(OutcomePosting::class)->post(
        attributionId: (string) $fixture['attribution']->getKey(),
        conversionType: 'event_checkin',
        businessKey: $directChildKey,
        payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDay()),
    );

    expect($directChild->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and(fn () => app(OutcomePosting::class)->postInherited(
            sourceBusinessKey: $sourceKey,
            conversionType: 'event_checkin',
            businessKey: $directChildKey,
            payload: inheritedOutcomeChildPayload($childAt),
        ))->toThrow(InvalidArgumentException::class, 'replay does not match')
        ->and(AffiliateConversion::query()->count())->toBe(3);
});

test('inherited outcome rejects chaining from an inherited child', function (): void {
    $fixture = inheritedOutcomeFixture('INH-CHAIN');
    $sourceKey = 'inherited-outcome:registration:' . Str::uuid();
    $childKey = 'inherited-outcome:checkin:' . Str::uuid();

    inheritedOutcomeSource($fixture['attribution'], $sourceKey, $fixture['occurred_at']);

    AffiliateAttribution::query()->whereKey($fixture['attribution']->getKey())
        ->update(['expires_at' => $fixture['occurred_at']->addDays(90)]);

    $child = app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: $childKey,
        payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDays(31)),
    );

    expect($child->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and(fn () => app(OutcomePosting::class)->postInherited(
            sourceBusinessKey: $childKey,
            conversionType: 'event_checkin',
            businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
            payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDays(32)),
        ))->toThrow(InvalidArgumentException::class, 'must be a direct outcome')
        ->and(AffiliateConversion::query()->count())->toBe(2);
});

test('cross-owner delegated program is rejected at the direct owner gate and inherited preflight', function (): void {
    inheritedOutcomeWithOwnerConfig(function (): void {
        $fixture = inheritedOutcomeDelegatedFixture();
        $creator = $fixture['creator'];
        $affiliate = $fixture['affiliate'];
        $program = $fixture['program'];
        $link = $fixture['link'];
        $occurredAt = CarbonImmutable::now()->addMinutes(5)->startOfSecond();
        $expiresAt = $occurredAt->addDays(30);
        $sourceKey = 'inherited-outcome:registration:' . Str::uuid();

        expect($link->participation_grant_id)->not->toBeNull();

        $attribution = OwnerContext::withOwner($creator, fn (): AffiliateAttribution => AffiliateAttribution::create([
            'affiliate_id' => (string) $affiliate->getKey(),
            'affiliate_code' => $affiliate->code,
            'affiliate_link_id' => (string) $link->getKey(),
            'affiliate_program_id' => (string) $program->getKey(),
            'subject_type' => 'event',
            'subject_key' => 'event:delegated-inherited-outcome',
            'subject_instance' => 'default',
            'cookie_value' => 'delegated-inherited-outcome-' . Str::uuid(),
            'cart_instance' => 'default',
            'channel' => 'share',
            'origin' => 'share_link',
            'sharer_user_id' => (string) Str::uuid(),
            'expires_at' => $expiresAt,
            'first_seen_at' => $occurredAt->subDay(),
            'last_referred_at' => $occurredAt->subDay(),
            'last_seen_at' => $occurredAt->subDay(),
        ]));

        OwnerContext::withOwner($creator, function () use ($affiliate, $program, $link, $attribution, $creator, $sourceKey, $occurredAt): void {
            expect(fn () => inheritedOutcomeSource($attribution, $sourceKey, $occurredAt))
                ->toThrow(InvalidArgumentException::class, 'outside the affiliate owner scope')
                ->and(AffiliateConversion::query()->count())->toBe(0);

            $source = new AffiliateConversion;
            $source->forceFill([
                'affiliate_id' => (string) $affiliate->getKey(),
                'affiliate_code' => $affiliate->code,
                'affiliate_attribution_id' => (string) $attribution->getKey(),
                'affiliate_link_id' => (string) $link->getKey(),
                'affiliate_program_id' => (string) $program->getKey(),
                'external_reference' => mb_substr($sourceKey, 0, 120),
                'idempotency_key' => hash('sha256', $sourceKey),
                'conversion_type' => 'event_registration',
                'event_type' => 'event_registration',
                'subtotal_minor' => 10000,
                'value_minor' => 10000,
                'commission_minor' => 500,
                'commission_currency' => 'MYR',
                'status' => ApprovedConversion::class,
                'subject_type' => 'event',
                'subject_key' => 'event:delegated-inherited-outcome',
                'subject_instance' => 'default',
                'owner_type' => $creator->getMorphClass(),
                'owner_id' => (string) $creator->getKey(),
                'occurred_at' => $occurredAt,
                'approved_at' => $occurredAt,
            ]);

            expect($source->save())->toBeTrue();

            expect(fn () => app(OutcomePosting::class)->postInherited(
                sourceBusinessKey: $sourceKey,
                conversionType: 'event_checkin',
                businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
                payload: inheritedOutcomeChildPayload($occurredAt->addDays(31)),
            ))->toThrow(InvalidArgumentException::class, 'outside the affiliate owner scope')
                ->and(AffiliateConversion::query()->count())->toBe(1);
        });
    });
});

test('inherited outcome rejects a native cart frozen source by its canonical hash preimage', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'INH-CART-' . Str::upper(Str::random(6)),
        'name' => 'Inherited Cart Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart);
    $cart->add('inherited-cart-item', 'Inherited cart item', 100.00, 1);
    $attribution = AffiliateAttribution::query()
        ->where('affiliate_id', $affiliate->getKey())
        ->where('cart_identifier', $cart->getIdentifier())
        ->firstOrFail();
    $explicitKey = 'inherited-cart-' . Str::uuid();
    $occurredAt = CarbonImmutable::now()->startOfSecond();

    $conversion = app(CartConversionRecording::class)->recordFrozen($cart, (string) $attribution->getKey(), [
        'idempotency_key' => $explicitKey,
        'external_reference' => 'inheritance-cart-source',
        'conversion_type' => 'purchase',
        'subtotal' => 10_000,
        'total' => 10_000,
        'commission_currency' => 'MYR',
        'occurred_at' => $occurredAt,
    ]);

    $preimage = implode('|', [
        'affiliate-conversion',
        $attribution->owner_type ?? 'global',
        $attribution->owner_id ?? 'global',
        (string) $affiliate->getKey(),
        $explicitKey,
    ]);
    $stored = AffiliateConversion::query()->sole();

    expect($conversion)->not->toBeNull()
        ->and($stored->id)->toBe($conversion->id)
        ->and($stored->idempotency_key)->toBe(hash('sha256', $preimage))
        ->and($stored->posting_event_key)->not->toBeNull()
        ->and(fn () => app(OutcomePosting::class)->postInherited(
            sourceBusinessKey: $preimage,
            conversionType: 'event_checkin',
            businessKey: 'inherited-outcome:checkin:' . Str::uuid(),
            payload: inheritedOutcomeChildPayload($occurredAt->addDays(31)),
        ))->toThrow(InvalidArgumentException::class, 'must be a direct outcome')
        ->and(AffiliateConversion::query()->count())->toBe(1);
});

test('inherited source metadata and identity fields are immutable on model updates', function (): void {
    $fixture = inheritedOutcomeFixture('INH-IMMUTABLE');
    $sourceKey = 'inherited-outcome:registration:' . Str::uuid();
    $childKey = 'inherited-outcome:checkin:' . Str::uuid();

    $source = inheritedOutcomeSource($fixture['attribution'], $sourceKey, $fixture['occurred_at']);
    $child = app(OutcomePosting::class)->postInherited(
        sourceBusinessKey: $sourceKey,
        conversionType: 'event_checkin',
        businessKey: $childKey,
        payload: inheritedOutcomeChildPayload($fixture['occurred_at']->addDays(10)),
    );

    expect($child->disposition)->toBe(AffiliateOutcomeDisposition::Created);

    $freshChild = fn (): AffiliateConversion => AffiliateConversion::query()->findOrFail($child->conversion?->id);
    $freshSource = fn (): AffiliateConversion => AffiliateConversion::query()->findOrFail($source->conversion?->id);

    expect(fn () => $freshChild()->update(['metadata' => array_merge($freshChild()->metadata ?? [], ['inherited_source_conversion_id' => (string) Str::uuid()])]))
        ->toThrow(LogicException::class);

    $withoutSourceKey = $freshChild()->metadata ?? [];
    unset($withoutSourceKey['inherited_source_business_key']);

    expect(fn () => $freshChild()->update(['metadata' => $withoutSourceKey]))
        ->toThrow(LogicException::class);

    expect(fn () => $freshSource()->update(['metadata' => array_merge($freshSource()->metadata ?? [], ['inherited_source_business_key' => $sourceKey])]))
        ->toThrow(LogicException::class);

    expect(fn () => $freshChild()->update(['affiliate_id' => (string) Str::uuid()]))
        ->toThrow(LogicException::class);

    $childId = (string) $child->conversion?->id;
    expect($freshChild()->update(['metadata' => array_merge($freshChild()->metadata ?? [], ['host_note' => 'kept'])]))->toBeTrue()
        ->and($freshChild()->metadata['host_note'] ?? null)->toBe('kept')
        ->and($freshChild()->metadata['inherited_source_business_key'] ?? null)->toBe($sourceKey)
        ->and($freshChild()->update(['status' => ReversedConversion::class]))->toBeTrue()
        ->and($freshChild()->status->equals(ReversedConversion::class))->toBeTrue()
        ->and((string) $freshChild()->getKey())->toBe($childId);
});
