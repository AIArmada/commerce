<?php

declare(strict_types=1);

use AIArmada\Affiliates\Data\AffiliateOutcomeDisposition;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Attribution\Actions\CreateTrackingLink;
use AIArmada\Affiliates\Features\Attribution\Actions\UpdateTrackingLink;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionActivity;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionReader;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionRecord;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionDistribution;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionTracking;
use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\ExternalReferralAuthorization;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Attribution\Extensions\AffiliateLinkGate;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\OutcomePosting;
use AIArmada\Affiliates\Features\Conversions\Api\VerifiedServicePosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramEnrollment;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Api\TrackingProgramGuard;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramParticipationGrant;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Data\LinkGateContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function programTrackingProgram(array $attributes = []): AffiliateProgram
{
    $slug = 'eligibility-' . Str::uuid();

    return AffiliateProgram::create(array_merge([
        'name' => 'Eligibility Program ' . $slug,
        'slug' => $slug,
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'requires_approval' => false,
        'default_commission_rate_basis_points' => 1000,
        'commission_type' => CommissionType::Percentage,
        'cookie_lifetime_days' => 30,
    ], $attributes));
}

function programTrackingMembership(string $affiliateId, string $programId, array $attributes = []): AffiliateProgramMembership
{
    return AffiliateProgramMembership::create(array_merge([
        'affiliate_id' => $affiliateId,
        'program_id' => $programId,
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(3),
        'approved_at' => CarbonImmutable::now()->subDays(2),
    ], $attributes));
}

function programTrackingDelegatedMembership(string $affiliateId, string $programId): void
{
    $now = CarbonImmutable::now();

    DB::table((new AffiliateProgramMembership)->getTable())->insert([
        'id' => (string) Str::uuid(),
        'affiliate_id' => $affiliateId,
        'program_id' => $programId,
        'participation_grant_id' => (string) Str::uuid(),
        'status' => MembershipStatus::Approved->value,
        'applied_at' => $now->subDays(3),
        'approved_at' => $now->subDays(2),
        'created_at' => $now,
        'updated_at' => $now,
    ]);
}

beforeEach(function (): void {
    config(['affiliates.links.allowed_hosts' => ['example.test']]);

    $this->affiliate = Affiliate::create([
        'code' => 'ELIG-' . Str::upper(Str::random(8)),
        'name' => 'Eligibility Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
});

test('creates a program tracking link for an approved membership on a private approval program', function (): void {
    $program = programTrackingProgram([
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
    ]);
    programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey());

    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);

    expect($link->program_id)->toBe((string) $program->getKey())
        ->and($link->trackedLink()->exists())->toBeTrue();
});

test('rejects program tracking links when the affiliate is not eligible', function (array $programAttributes, mixed $membership): void {
    $program = programTrackingProgram($programAttributes);

    if ($membership === 'delegated') {
        programTrackingDelegatedMembership((string) $this->affiliate->getKey(), (string) $program->getKey());
    } elseif (is_array($membership)) {
        programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey(), $membership);
    }

    expect(fn () => app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]))->toThrow(AuthorizationException::class)
        ->and(AffiliateLink::query()->where('program_id', $program->getKey())->count())->toBe(0);
})->with([
    'private program without membership' => [[
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => false,
    ], null],
    'public approval program without membership' => [[
        'requires_approval' => true,
    ], null],
    'draft program with approved membership' => [[
        'status' => ProgramStatus::Draft,
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
    ], []],
    'paused program with approved membership' => [[
        'status' => ProgramStatus::Paused,
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
    ], []],
    'ended program with approved membership' => [[
        'ends_at' => CarbonImmutable::now()->subDay(),
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
    ], []],
    'future program with approved membership' => [[
        'starts_at' => CarbonImmutable::now()->addDay(),
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
    ], []],
    'pending membership on public auto-approval program' => [[], [
        'status' => MembershipStatus::Pending,
        'approved_at' => null,
    ]],
    'suspended membership on public auto-approval program' => [[], [
        'status' => MembershipStatus::Suspended,
        'suspended_at' => CarbonImmutable::now(),
    ]],
    'rejected membership on public auto-approval program' => [[], [
        'status' => MembershipStatus::Rejected,
        'rejected_at' => CarbonImmutable::now(),
    ]],
    'expired membership on public auto-approval program' => [[], [
        'expires_at' => CarbonImmutable::now()->subDay(),
    ]],
    'future-approved membership' => [[], [
        'approved_at' => CarbonImmutable::now()->addDay(),
    ]],
    'delegated membership on public auto-approval program' => [[], 'delegated'],
]);

test('update rejects binding a link to an ineligible program and accepts an eligible one', function (): void {
    $ineligible = programTrackingProgram([
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
    ]);
    $eligible = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event');

    expect(fn () => app(UpdateTrackingLink::class)->handle((string) $link->getKey(), [
        'program_id' => $ineligible->getKey(),
    ]))->toThrow(AuthorizationException::class)
        ->and(AffiliateLink::query()->findOrFail($link->getKey())->program_id)->toBeNull();

    $updated = app(UpdateTrackingLink::class)->handle((string) $link->getKey(), [
        'program_id' => $eligible->getKey(),
    ]);

    expect($updated->program_id)->toBe((string) $eligible->getKey());
});

test('link gate blocks a program link after membership suspension', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $tracked = $link->trackedLink()->firstOrFail();
    $context = new LinkGateContext((string) $tracked->getKey(), $tracked->slug, $tracked->subject_type, $tracked->subject_id);

    expect(app(AffiliateLinkGate::class)->blockedReason($context))->toBeNull();

    programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey(), [
        'status' => MembershipStatus::Suspended,
        'suspended_at' => CarbonImmutable::now(),
    ]);

    expect(app(AffiliateLinkGate::class)->blockedReason($context))->toBe('affiliate_link_inactive');
});

test('link gate blocks a program link when the program pauses', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $tracked = $link->trackedLink()->firstOrFail();
    $context = new LinkGateContext((string) $tracked->getKey(), $tracked->slug, $tracked->subject_type, $tracked->subject_id);

    $program->update(['status' => ProgramStatus::Paused]);

    expect(app(AffiliateLinkGate::class)->blockedReason($context))->toBe('affiliate_link_inactive');
});

test('verified link visit persists program identity and program cookie expiry', function (): void {
    config(['affiliates.tracking.attribution_ttl_days' => 30]);

    $program = programTrackingProgram(['cookie_lifetime_days' => 7]);
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);

    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        [
            'affiliate_link_id' => $link->getKey(),
            'affiliate_program_id' => (string) Str::uuid(),
            'subject_key' => 'event:eligibility',
            'ip_address' => '203.0.113.9',
        ],
        'eligibility-visit-cookie',
    );

    $attribution = AffiliateAttribution::query()->whereKey($data->id)->firstOrFail();

    expect($data->affiliateProgramId)->toBe((string) $program->getKey())
        ->and($attribution->affiliate_program_id)->toBe((string) $program->getKey())
        ->and($attribution->expires_at->greaterThan(CarbonImmutable::now()->addDays(6)))->toBeTrue()
        ->and($attribution->expires_at->lessThan(CarbonImmutable::now()->addDays(8)))->toBeTrue();
});

test('policy cookie lifetime wins over the program column for link visits', function (): void {
    $program = programTrackingProgram(['cookie_lifetime_days' => 30]);

    $policies = app(ProgramPolicyAdministration::class);
    $versionId = $policies->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'cookie_lifetime_days' => 14,
    ]);
    $policies->activate($versionId, CarbonImmutable::now()->subDay());

    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);

    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.10'],
        'eligibility-policy-cookie',
    );

    $attribution = AffiliateAttribution::query()->whereKey($data->id)->firstOrFail();

    expect($attribution->expires_at->greaterThan(CarbonImmutable::now()->addDays(13)))->toBeTrue()
        ->and($attribution->expires_at->lessThan(CarbonImmutable::now()->addDays(15)))->toBeTrue();
});

test('programless visit keeps global expiry and no program identity', function (): void {
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['ip_address' => '203.0.113.11'],
        'eligibility-programless-cookie',
    );

    $attribution = AffiliateAttribution::query()->whereKey($data->id)->firstOrFail();

    expect($data->affiliateProgramId)->toBeNull()
        ->and($attribution->affiliate_program_id)->toBeNull()
        ->and($attribution->expires_at->greaterThan(CarbonImmutable::now()->addDays(29)))->toBeTrue()
        ->and($attribution->expires_at->lessThan(CarbonImmutable::now()->addDays(31)))->toBeTrue();
});

test('link visit is not attributed after membership suspension', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey(), [
        'status' => MembershipStatus::Suspended,
        'suspended_at' => CarbonImmutable::now(),
    ]);

    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.12'],
        'eligibility-suspended-cookie',
    );

    expect($data)->toBeNull()
        ->and(AffiliateAttribution::query()->where('cookie_value', 'eligibility-suspended-cookie')->count())->toBe(0);
});

test('passive touch does not extend program expiry beyond the last referral bound', function (): void {
    config(['affiliates.tracking.attribution_ttl_days' => 90]);

    $program = programTrackingProgram(['cookie_lifetime_days' => 30]);
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.13'],
        'eligibility-touch-cookie',
    );

    $lastReferredAt = CarbonImmutable::now()->subDays(25);
    AffiliateAttribution::query()->whereKey($data->id)->update([
        'last_referred_at' => $lastReferredAt,
        'first_seen_at' => $lastReferredAt,
        'expires_at' => $lastReferredAt->addDays(30),
    ]);

    $touched = app(AttributionActivity::class)->touch('eligibility-touch-cookie');

    $stored = AffiliateAttribution::query()->findOrFail($data->id);

    expect($touched)->not->toBeNull()
        ->and($touched->expiresAt->lessThan(CarbonImmutable::now()->addDays(6)))->toBeTrue()
        ->and($stored->expires_at->greaterThan($lastReferredAt->addDays(30)->subSeconds(5)))->toBeTrue()
        ->and($stored->expires_at->lessThan($lastReferredAt->addDays(30)->addSeconds(5)))->toBeTrue();
});

test('passive touch is refused after membership suspension', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.14'],
        'eligibility-touch-suspended',
    );
    programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey(), [
        'status' => MembershipStatus::Suspended,
        'suspended_at' => CarbonImmutable::now(),
    ]);

    expect(app(AttributionActivity::class)->touch('eligibility-touch-suspended'))->toBeNull();
});

test('cart attach from cookie preserves program identity and its expiry bound', function (): void {
    $program = programTrackingProgram(['cookie_lifetime_days' => 30]);
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.15'],
        'eligibility-cart-cookie',
    );
    $boundedExpiry = CarbonImmutable::now()->addDays(3);
    AffiliateAttribution::query()->whereKey($data->id)->update(['expires_at' => $boundedExpiry]);

    $cart = app('cart')->getCurrentCart();
    $attached = app(CartAttribution::class)->attachFromCookie($cart, 'eligibility-cart-cookie');

    expect($attached)->not->toBeNull()
        ->and($attached->affiliateProgramId)->toBe((string) $program->getKey())
        ->and($attached->expiresAt->lessThan(CarbonImmutable::now()->addDays(4)))->toBeTrue()
        ->and($attached->expiresAt->greaterThan(CarbonImmutable::now()->addDays(2)))->toBeTrue()
        ->and(AffiliateAttribution::query()->findOrFail($data->id)->affiliate_link_id)->toBe((string) $link->getKey());
});

test('cart attach trusts the persisted link program over context', function (): void {
    $program = programTrackingProgram();
    $otherProgram = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);

    $cart = app('cart')->getCurrentCart();
    $attached = app(CartAttribution::class)->attach((string) $this->affiliate->getKey(), $cart, [
        'affiliate_link_id' => $link->getKey(),
        'affiliate_program_id' => $otherProgram->getKey(),
    ]);

    expect($attached)->not->toBeNull()
        ->and($attached->affiliateProgramId)->toBe((string) $program->getKey());
});

test('cart attach rejects an ineligible context program', function (): void {
    $program = programTrackingProgram([
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
    ]);

    $cart = app('cart')->getCurrentCart();
    $attached = app(CartAttribution::class)->attach((string) $this->affiliate->getKey(), $cart, [
        'affiliate_program_id' => $program->getKey(),
    ]);

    expect($attached)->toBeNull()
        ->and(AffiliateAttribution::query()->where('cart_identifier', $cart->getIdentifier())->count())->toBe(0);
});

test('standalone outcome records an eligible program and rejects a suspended membership', function (): void {
    $program = programTrackingProgram();

    $result = app(OutcomePosting::class)->post(
        null,
        'signup',
        'eligibility-outcome:eligible',
        [
            'dispatch_event' => false,
            'affiliate_program_id' => $program->getKey(),
            'subject_key' => 'user:eligibility-1',
            'origin' => 'host_signal',
        ],
        (string) $this->affiliate->getKey(),
    );

    expect($result->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and($result->conversion->affiliateProgramId)->toBe((string) $program->getKey());

    programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey(), [
        'status' => MembershipStatus::Suspended,
        'suspended_at' => CarbonImmutable::now(),
    ]);

    expect(fn () => app(OutcomePosting::class)->post(
        null,
        'signup',
        'eligibility-outcome:suspended',
        [
            'dispatch_event' => false,
            'affiliate_program_id' => $program->getKey(),
            'subject_key' => 'user:eligibility-2',
            'origin' => 'host_signal',
        ],
        (string) $this->affiliate->getKey(),
    ))->toThrow(InvalidArgumentException::class)
        ->and(AffiliateConversion::query()->count())->toBe(1);
});

test('outcome eligibility is evaluated at the occurrence time', function (): void {
    $program = programTrackingProgram([
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
    ]);
    programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey(), [
        'applied_at' => CarbonImmutable::now()->subDays(4),
        'approved_at' => CarbonImmutable::now()->subDay(),
    ]);

    expect(fn () => app(OutcomePosting::class)->post(
        null,
        'signup',
        'eligibility-outcome:before-approval',
        [
            'dispatch_event' => false,
            'affiliate_program_id' => $program->getKey(),
            'subject_key' => 'user:eligibility-before',
            'origin' => 'host_signal',
            'occurred_at' => CarbonImmutable::now()->subDays(2),
        ],
        (string) $this->affiliate->getKey(),
    ))->toThrow(InvalidArgumentException::class);

    $result = app(OutcomePosting::class)->post(
        null,
        'signup',
        'eligibility-outcome:after-approval',
        [
            'dispatch_event' => false,
            'affiliate_program_id' => $program->getKey(),
            'subject_key' => 'user:eligibility-after',
            'origin' => 'host_signal',
            'occurred_at' => CarbonImmutable::now()->subHours(12),
        ],
        (string) $this->affiliate->getKey(),
    );

    expect($result->disposition)->toBe(AffiliateOutcomeDisposition::Created);
});

test('attributed outcome replay survives later suspension but new outcomes are rejected', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        [
            'affiliate_link_id' => $link->getKey(),
            'subject_key' => 'event:eligibility-replay',
            'ip_address' => '203.0.113.16',
        ],
        'eligibility-replay-cookie',
    );

    $first = app(OutcomePosting::class)->post(
        attributionId: (string) $data->id,
        conversionType: 'event_checkin',
        businessKey: 'eligibility-outcome:replay',
        payload: ['dispatch_event' => false],
    );

    programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey(), [
        'status' => MembershipStatus::Suspended,
        'suspended_at' => CarbonImmutable::now(),
    ]);

    $replay = app(OutcomePosting::class)->post(
        attributionId: (string) $data->id,
        conversionType: 'event_checkin',
        businessKey: 'eligibility-outcome:replay',
        payload: ['dispatch_event' => false],
    );

    expect($first->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and($replay->disposition)->toBe(AffiliateOutcomeDisposition::Replayed)
        ->and($replay->conversion?->id)->toBe($first->conversion?->id)
        ->and(fn () => app(OutcomePosting::class)->post(
            attributionId: (string) $data->id,
            conversionType: 'event_checkin',
            businessKey: 'eligibility-outcome:after-suspension',
            payload: ['dispatch_event' => false],
        ))->toThrow(InvalidArgumentException::class)
        ->and(AffiliateConversion::query()->count())->toBe(1);
});

test('cart conversion rejects a conflicting payload program, uses the attribution program and replays after suspension', function (): void {
    $program = programTrackingProgram();
    $otherProgram = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        [
            'affiliate_link_id' => $link->getKey(),
            'subject_key' => 'event:eligibility-conversion',
            'ip_address' => '203.0.113.17',
        ],
        'eligibility-conversion-cookie',
    );

    $payload = [
        'affiliate_attribution_id' => (string) $data->id,
        'idempotency_key' => 'eligibility-conversion-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ];

    expect(fn () => app(CartConversionRecording::class)->recordForOrderPayload([...$payload, 'affiliate_program_id' => $otherProgram->getKey()]))
        ->toThrow(InvalidArgumentException::class)
        ->and(AffiliateConversion::query()->count())->toBe(0);

    $recorded = app(CartConversionRecording::class)->recordForOrderPayload($payload);

    expect($recorded)->not->toBeNull()
        ->and($recorded->affiliateProgramId)->toBe((string) $program->getKey());

    programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey(), [
        'status' => MembershipStatus::Suspended,
        'suspended_at' => CarbonImmutable::now(),
    ]);

    $replay = app(CartConversionRecording::class)->recordForOrderPayload($payload);

    expect($replay?->id)->toBe($recorded->id)
        ->and(app(CartConversionRecording::class)->recordForOrderPayload(array_replace($payload, ['idempotency_key' => 'eligibility-conversion-2'])))->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(1);
});

test('cart conversion without an eligible program membership records nothing', function (): void {
    $program = programTrackingProgram([
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
    ]);

    $recorded = app(CartConversionRecording::class)->recordForOrderPayload([
        'affiliate_id' => (string) $this->affiliate->getKey(),
        'affiliate_program_id' => $program->getKey(),
        'idempotency_key' => 'eligibility-conversion-ineligible',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ]);

    expect($recorded)->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

/** @return array{0: User, 1: User, 2: Affiliate, 3: AffiliateProgram, 4: string, 5: AffiliateLink} */
function delegatedEligibilityFixture(): array
{
    $suffix = Str::lower(Str::random(8));
    $creator = User::query()->create([
        'name' => 'Delegated Eligibility Creator',
        'email' => 'delegated-eligibility-creator-' . $suffix . '@example.com',
        'password' => 'secret',
    ]);
    $merchant = User::query()->create([
        'name' => 'Delegated Eligibility Merchant',
        'email' => 'delegated-eligibility-merchant-' . $suffix . '@example.com',
        'password' => 'secret',
    ]);

    $affiliate = OwnerContext::withOwner($creator, fn () => Affiliate::create([
        'code' => 'ELIG-DELEG-' . Str::upper(Str::random(6)),
        'name' => 'Delegated Eligibility Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]));
    $program = OwnerContext::withOwner($merchant, fn () => programTrackingProgram([
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
    ]));

    $scope = new ProgramParticipationScope('merchant-site', 'commercial-offer', 'affiliate-ledger');
    $grants = app(ProgramParticipationAdministration::class);
    $grantId = OwnerContext::withOwner($merchant, fn (): string => $grants->issue($program->id, $affiliate->id, $scope));

    OwnerContext::withOwner($creator, fn () => app(ProgramEnrollment::class)->join($affiliate->id, $program->id, $scope));

    expect(OwnerContext::withOwner($merchant, fn (): bool => $grants->review($grantId, true)))->toBeTrue();

    $linkData = OwnerContext::withOwner($creator, fn () => app(TrackingLinkAdministration::class)->createForExternalReferral(
        (string) $affiliate->getKey(),
        'https://merchant.example/offer',
        'merchant.example',
        'an_ref',
        ['program_id' => $program->getKey()],
        $grantId,
    ));

    $link = AffiliateLink::query()->withoutGlobalScope('affiliate_owner')->whereKey($linkData->id)->firstOrFail();

    return [$creator, $merchant, $affiliate, $program, $grantId, $link];
}

function withDelegatedEligibilityOwnerConfig(Closure $callback): void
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

test('delegated read and lock both reject membership expiry equality at occurrence', function (): void {
    withDelegatedEligibilityOwnerConfig(function (): void {
        [$creator, , $affiliate, $program, , $link] = delegatedEligibilityFixture();

        $expiresAt = CarbonImmutable::now()->addDay()->startOfSecond();
        DB::table((new AffiliateProgramMembership)->getTable())
            ->where('affiliate_id', $affiliate->getKey())
            ->where('program_id', $program->getKey())
            ->update(['expires_at' => $expiresAt]);

        $guard = app(TrackingProgramGuard::class);
        $connectionId = spl_object_id((new AffiliateProgram)->getConnection());

        expect(OwnerContext::withOwner($creator, fn (): bool => $guard->isEligibleForTracking((string) $affiliate->getKey(), (string) $program->getKey(), $expiresAt->subSecond(), (string) $link->getKey())))->toBeTrue()
            ->and(OwnerContext::withOwner($creator, fn () => DB::transaction(fn () => $guard->lockEligibleForTracking((string) $affiliate->getKey(), (string) $program->getKey(), $connectionId, $expiresAt->subSecond(), (string) $link->getKey()))))->not->toBeNull()
            ->and(OwnerContext::withOwner($creator, fn (): bool => $guard->isEligibleForTracking((string) $affiliate->getKey(), (string) $program->getKey(), $expiresAt, (string) $link->getKey())))->toBeFalse()
            ->and(fn () => OwnerContext::withOwner($creator, fn () => DB::transaction(fn () => $guard->lockEligibleForTracking((string) $affiliate->getKey(), (string) $program->getKey(), $connectionId, $expiresAt, (string) $link->getKey()))))
            ->toThrow(AuthorizationException::class);
    });
});

test('delegated read and lock both reject a historical occurrence in a now-ended program', function (): void {
    withDelegatedEligibilityOwnerConfig(function (): void {
        [$creator, $merchant, $affiliate, $program, $grantId, $link] = delegatedEligibilityFixture();

        DB::table((new AffiliateProgramMembership)->getTable())
            ->where('affiliate_id', $affiliate->getKey())
            ->where('program_id', $program->getKey())
            ->update([
                'applied_at' => CarbonImmutable::now()->subDays(4),
                'approved_at' => CarbonImmutable::now()->subDays(3),
            ]);
        DB::table((new AffiliateProgramParticipationGrant)->getTable())
            ->where('id', $grantId)
            ->update(['created_at' => CarbonImmutable::now()->subDays(3)]);

        $occurredAt = CarbonImmutable::now()->subHours(2);

        expect(OwnerContext::withOwner($creator, fn (): bool => app(TrackingProgramGuard::class)->isEligibleForTracking((string) $affiliate->getKey(), (string) $program->getKey(), $occurredAt, (string) $link->getKey())))->toBeTrue();

        OwnerContext::withOwner($merchant, fn () => $program->update(['ends_at' => CarbonImmutable::now()->subHour()]));

        $guard = app(TrackingProgramGuard::class);
        $connectionId = spl_object_id((new AffiliateProgram)->getConnection());

        expect(OwnerContext::withOwner($creator, fn (): bool => $guard->isEligibleForTracking((string) $affiliate->getKey(), (string) $program->getKey(), $occurredAt, (string) $link->getKey())))->toBeFalse()
            ->and(fn () => OwnerContext::withOwner($creator, fn () => DB::transaction(fn () => $guard->lockEligibleForTracking((string) $affiliate->getKey(), (string) $program->getKey(), $connectionId, $occurredAt, (string) $link->getKey()))))
            ->toThrow(AuthorizationException::class);
    });
});

test('delegated cross-owner managed link stays eligible until its grant is revoked', function (): void {
    $previousOwnerEnabled = config('affiliates.owner.enabled');
    $previousIncludeGlobal = config('affiliates.owner.include_global');
    $previousAutoAssign = config('affiliates.owner.auto_assign_on_create');

    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);

    try {
        $creator = User::query()->create([
            'name' => 'Delegated Creator',
            'email' => 'eligibility-delegated-creator@example.com',
            'password' => 'secret',
        ]);
        $merchant = User::query()->create([
            'name' => 'Delegated Merchant',
            'email' => 'eligibility-delegated-merchant@example.com',
            'password' => 'secret',
        ]);

        $affiliate = OwnerContext::withOwner($creator, fn () => Affiliate::create([
            'code' => 'ELIG-DELEGATED',
            'name' => 'Delegated Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ]));
        $program = OwnerContext::withOwner($merchant, fn () => programTrackingProgram([
            'visibility' => ProgramVisibility::Private,
            'requires_approval' => true,
        ]));

        $scope = new ProgramParticipationScope('merchant-site', 'commercial-offer', 'affiliate-ledger');
        $grants = app(ProgramParticipationAdministration::class);
        $grantId = OwnerContext::withOwner($merchant, fn (): string => $grants->issue($program->id, $affiliate->id, $scope));

        OwnerContext::withOwner($creator, fn () => app(ProgramEnrollment::class)->join($affiliate->id, $program->id, $scope));

        expect(OwnerContext::withOwner($merchant, fn (): bool => $grants->review($grantId, true)))->toBeTrue();

        app()->instance(ExternalReferralAuthorization::class, new class implements ExternalReferralAuthorization
        {
            public function allows(string $trackingLinkId, string $publicLinkId): bool
            {
                return true;
            }
        });

        $linkData = OwnerContext::withOwner($creator, fn () => app(TrackingLinkAdministration::class)->createForExternalReferral(
            (string) $affiliate->getKey(),
            'https://merchant.example/offer',
            'merchant.example',
            'an_ref',
            ['program_id' => $program->getKey()],
            $grantId,
        ));

        $link = AffiliateLink::query()->withoutGlobalScope('affiliate_owner')->whereKey($linkData->id)->firstOrFail();
        $tracked = OwnerContext::withOwner($creator, fn () => $link->trackedLink()->firstOrFail());
        $context = new LinkGateContext((string) $tracked->getKey(), $tracked->slug, $tracked->subject_type, $tracked->subject_id);
        $guard = app(TrackingProgramGuard::class);

        expect(OwnerContext::withOwner($creator, fn (): ?string => app(AffiliateLinkGate::class)->blockedReason($context)))->toBeNull()
            ->and(OwnerContext::withOwner($creator, fn (): bool => $guard->isEligibleForTracking((string) $affiliate->getKey(), (string) $program->getKey(), CarbonImmutable::now(), (string) $link->getKey())))->toBeTrue();

        expect(OwnerContext::withOwner($merchant, fn (): bool => $grants->revoke($grantId)))->toBeTrue()
            ->and(OwnerContext::withOwner($creator, fn (): bool => $guard->isEligibleForTracking((string) $affiliate->getKey(), (string) $program->getKey(), CarbonImmutable::now(), (string) $link->getKey())))->toBeFalse()
            ->and(OwnerContext::withOwner($creator, fn (): bool => $guard->isEligibleForTracking((string) $affiliate->getKey(), (string) $program->getKey(), CarbonImmutable::now()->subMinutes(1), (string) $link->getKey())))->toBeFalse()
            ->and(OwnerContext::withOwner($creator, fn (): ?string => app(AffiliateLinkGate::class)->blockedReason($context)))->toBe('affiliate_link_inactive');
    } finally {
        config([
            'affiliates.owner.enabled' => $previousOwnerEnabled,
            'affiliates.owner.include_global' => $previousIncludeGlobal,
            'affiliates.owner.auto_assign_on_create' => $previousAutoAssign,
        ]);
    }
});

test('a new programless referral on the same cookie clears stale program identity', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $first = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.21'],
        'eligibility-clear-cookie',
    );

    $second = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['ip_address' => '203.0.113.21'],
        'eligibility-clear-cookie',
    );

    $stored = AffiliateAttribution::query()->findOrFail($first->id);

    expect($second->affiliateProgramId)->toBeNull()
        ->and($second->id)->toBe($first->id)
        ->and($stored->affiliate_program_id)->toBeNull()
        ->and($stored->affiliate_link_id)->toBeNull();
});

test('a programless link referral replaces program identity on the same cookie', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $programlessLink = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/other');
    $first = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.22'],
        'eligibility-replace-link-cookie',
    );

    app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $programlessLink->getKey(), 'ip_address' => '203.0.113.22'],
        'eligibility-replace-link-cookie',
    );

    $stored = AffiliateAttribution::query()->findOrFail($first->id);

    expect($stored->affiliate_program_id)->toBeNull()
        ->and($stored->affiliate_link_id)->toBe((string) $programlessLink->getKey());
});

test('a referral for a different affiliate on the same cookie clears stale identity and subject', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
        'subject_type' => 'event',
        'subject_key' => 'event:eligibility-switch',
    ]);
    $first = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        [
            'affiliate_link_id' => $link->getKey(),
            'subject_type' => 'event',
            'subject_key' => 'event:eligibility-switch',
            'ip_address' => '203.0.113.23',
        ],
        'eligibility-switch-cookie',
    );

    $other = Affiliate::create([
        'code' => 'ELIG-SWITCH-' . Str::upper(Str::random(4)),
        'name' => 'Switch Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);

    $second = app(AttributionTracking::class)->track(
        $other->code,
        ['ip_address' => '203.0.113.23'],
        'eligibility-switch-cookie',
    );

    $stored = AffiliateAttribution::query()->findOrFail($first->id);

    expect($second->affiliateId)->toBe((string) $other->getKey())
        ->and($stored->affiliate_id)->toBe((string) $other->getKey())
        ->and($stored->affiliate_program_id)->toBeNull()
        ->and($stored->affiliate_link_id)->toBeNull()
        ->and($stored->subject_type)->toBeNull()
        ->and($stored->subject_key)->toBeNull();
});

test('explicit cart attach with a programless link clears program identity', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $programlessLink = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/other');

    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.24'],
        'eligibility-cart-clear-cookie',
    );

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attachFromCookie($cart, 'eligibility-cart-clear-cookie');

    $attached = app(CartAttribution::class)->attach((string) $this->affiliate->getKey(), $cart, [
        'affiliate_link_id' => $programlessLink->getKey(),
    ]);

    $stored = AffiliateAttribution::query()->findOrFail($data->id);

    expect($attached)->not->toBeNull()
        ->and($attached->affiliateProgramId)->toBeNull()
        ->and($stored->affiliate_program_id)->toBeNull()
        ->and($stored->affiliate_link_id)->toBe((string) $programlessLink->getKey());
});

test('deactivated programless link visits are not attributed', function (): void {
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event');
    $link->update(['deactivated_at' => CarbonImmutable::now()]);

    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.25'],
        'eligibility-deactivated-cookie',
    );

    expect($data)->toBeNull()
        ->and(AffiliateAttribution::query()->where('cookie_value', 'eligibility-deactivated-cookie')->count())->toBe(0);
});

test('passive touch is capped at the earlier stored expiry', function (): void {
    $program = programTrackingProgram(['cookie_lifetime_days' => 30]);
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.26'],
        'eligibility-touch-cap-cookie',
    );

    $storedExpiry = CarbonImmutable::now()->addDays(3);
    AffiliateAttribution::query()->whereKey($data->id)->update([
        'last_referred_at' => CarbonImmutable::now()->subDays(25),
        'expires_at' => $storedExpiry,
    ]);

    $touched = app(AttributionActivity::class)->touch('eligibility-touch-cap-cookie');

    expect($touched)->not->toBeNull()
        ->and($touched->expiresAt->greaterThan(CarbonImmutable::now()->addDays(2)))->toBeTrue()
        ->and($touched->expiresAt->lessThan(CarbonImmutable::now()->addDays(4)))->toBeTrue();
});

test('passive touch under an unlimited program lifetime preserves the finite stored expiry', function (): void {
    $program = programTrackingProgram(['cookie_lifetime_days' => 0]);
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.27'],
        'eligibility-touch-unlimited-cookie',
    );

    AffiliateAttribution::query()->whereKey($data->id)->update([
        'expires_at' => CarbonImmutable::now()->addDays(10),
    ]);

    $touched = app(AttributionActivity::class)->touch('eligibility-touch-unlimited-cookie');

    expect($touched)->not->toBeNull()
        ->and($touched->expiresAt)->not->toBeNull()
        ->and($touched->expiresAt->greaterThan(CarbonImmutable::now()->addDays(9)))->toBeTrue()
        ->and($touched->expiresAt->lessThan(CarbonImmutable::now()->addDays(11)))->toBeTrue();
});

test('passive landing touch shortens expiry to the policy bound and rejects an elapsed bound', function (): void {
    $program = programTrackingProgram(['cookie_lifetime_days' => 30]);
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);

    $makeLanding = function (string $cookie, CarbonImmutable $lastReferredAt, CarbonImmutable $expiresAt) use ($link, $program): AffiliateAttribution {
        return AffiliateAttribution::create([
            'affiliate_id' => (string) $this->affiliate->getKey(),
            'affiliate_code' => $this->affiliate->code,
            'attribution_type' => 'landing',
            'affiliate_program_id' => (string) $program->getKey(),
            'affiliate_link_id' => (string) $link->getKey(),
            'cookie_value' => $cookie,
            'cart_instance' => 'default',
            'first_seen_at' => $lastReferredAt,
            'last_referred_at' => $lastReferredAt,
            'last_seen_at' => $lastReferredAt,
            'expires_at' => $expiresAt,
        ]);
    };

    $shortened = $makeLanding('eligibility-landing-shorten', CarbonImmutable::now()->subDays(25), CarbonImmutable::now()->addDays(60));
    DB::transaction(fn () => app(AttributionActivity::class)->touchPassiveLanding((string) $shortened->getKey()));

    expect($shortened->refresh()->expires_at->greaterThan(CarbonImmutable::now()->addDays(4)))->toBeTrue()
        ->and($shortened->expires_at->lessThan(CarbonImmutable::now()->addDays(6)))->toBeTrue();

    $elapsed = $makeLanding('eligibility-landing-elapsed', CarbonImmutable::now()->subDays(40), CarbonImmutable::now()->addDay());

    expect(fn () => DB::transaction(fn () => app(AttributionActivity::class)->touchPassiveLanding((string) $elapsed->getKey())))
        ->toThrow(RuntimeException::class)
        ->and($elapsed->refresh()->expires_at->greaterThan(CarbonImmutable::now()))->toBeTrue();
});

test('middleware expires a cookie whose passive touch is rejected', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.28'],
        'eligibility-mw-rejected',
    );
    programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey(), [
        'status' => MembershipStatus::Suspended,
        'suspended_at' => CarbonImmutable::now(),
    ]);

    $cookieName = (string) config('affiliates.cookies.name', 'affiliate_session');
    $response = $this->withUnencryptedCookie($cookieName, 'eligibility-mw-rejected')->get('/');

    $cookie = collect($response->headers->getCookies())->first(static fn ($candidate): bool => $candidate->getName() === $cookieName);

    expect($cookie)->not->toBeNull()
        ->and($cookie->getValue())->toBe('')
        ->and($cookie->getExpiresTime())->toBeLessThanOrEqual(time() + 5);
});

test('middleware sets the cookie expiry exactly to the persisted attribution expiry', function (): void {
    $program = programTrackingProgram(['cookie_lifetime_days' => 7]);
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.29'],
        'eligibility-mw-exact',
    );

    $cookieName = (string) config('affiliates.cookies.name', 'affiliate_session');
    $response = $this->withUnencryptedCookie($cookieName, 'eligibility-mw-exact')->get('/');

    $cookie = collect($response->headers->getCookies())->first(static fn ($candidate): bool => $candidate->getName() === $cookieName);

    expect($cookie)->not->toBeNull()
        ->and(abs($cookie->getExpiresTime() - $data->expiresAt->getTimestamp()))->toBeLessThanOrEqual(2);
});

test('passive cart attach does not revive an expired program attribution', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.31'],
        'eligibility-passive-expired-cookie',
    );

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attachFromCookie($cart, 'eligibility-passive-expired-cookie');

    $expiredAt = CarbonImmutable::now()->subDay();
    AffiliateAttribution::query()->whereKey($data->id)->update(['expires_at' => $expiredAt]);
    $lastReferredAt = AffiliateAttribution::query()->findOrFail($data->id)->last_referred_at;

    $attached = app(CartAttribution::class)->attach((string) $this->affiliate->getKey(), $cart, [
        'cookie_value' => 'eligibility-passive-expired-cookie',
    ]);

    $stored = AffiliateAttribution::query()->findOrFail($data->id);

    expect($attached)->toBeNull()
        ->and($stored->expires_at->lessThanOrEqualTo(CarbonImmutable::now()))->toBeTrue()
        ->and(abs($stored->expires_at->diffInSeconds($expiredAt)))->toBeLessThanOrEqual(2)
        ->and(abs($stored->last_referred_at->diffInSeconds($lastReferredAt)))->toBeLessThanOrEqual(2);
});

test('passive cart attach caps expiry at the current policy bound and preserves the referral time', function (): void {
    $program = programTrackingProgram(['cookie_lifetime_days' => 30]);
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.32'],
        'eligibility-passive-cap-cookie',
    );

    $lastReferredAt = CarbonImmutable::now()->subDays(25);
    AffiliateAttribution::query()->whereKey($data->id)->update([
        'last_referred_at' => $lastReferredAt,
        'expires_at' => CarbonImmutable::now()->addDays(20),
    ]);

    $cart = app('cart')->getCurrentCart();
    $attached = app(CartAttribution::class)->attachFromCookie($cart, 'eligibility-passive-cap-cookie');

    $stored = AffiliateAttribution::query()->findOrFail($data->id);

    expect($attached)->not->toBeNull()
        ->and($attached->expiresAt->greaterThan(CarbonImmutable::now()->addDays(4)))->toBeTrue()
        ->and($attached->expiresAt->lessThan(CarbonImmutable::now()->addDays(6)))->toBeTrue()
        ->and($stored->last_referred_at->greaterThan($lastReferredAt->subSeconds(5)))->toBeTrue()
        ->and($stored->last_referred_at->lessThan($lastReferredAt->addSeconds(5)))->toBeTrue();
});

test('passive cart attach returns null when the shortened policy bound has elapsed', function (): void {
    $program = programTrackingProgram(['cookie_lifetime_days' => 30]);
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.33'],
        'eligibility-passive-elapsed-cookie',
    );

    $storedExpiry = CarbonImmutable::now()->addDays(5);
    AffiliateAttribution::query()->whereKey($data->id)->update([
        'last_referred_at' => CarbonImmutable::now()->subDays(25),
        'expires_at' => $storedExpiry,
    ]);
    $program->update(['cookie_lifetime_days' => 10]);

    $cart = app('cart')->getCurrentCart();
    $attached = app(CartAttribution::class)->attachFromCookie($cart, 'eligibility-passive-elapsed-cookie');

    expect($attached)->toBeNull()
        ->and(AffiliateAttribution::query()->findOrFail($data->id)->expires_at->greaterThan(CarbonImmutable::now()->addDays(4)))->toBeTrue();
});

test('explicit fresh-link cart attach reattributes an expired program attribution', function (): void {
    $program = programTrackingProgram(['cookie_lifetime_days' => 30]);
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.34'],
        'eligibility-fresh-cookie',
    );

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attachFromCookie($cart, 'eligibility-fresh-cookie');
    AffiliateAttribution::query()->whereKey($data->id)->update(['expires_at' => CarbonImmutable::now()->subDay()]);

    $attached = app(CartAttribution::class)->attach((string) $this->affiliate->getKey(), $cart, [
        'affiliate_link_id' => $link->getKey(),
    ]);

    $stored = AffiliateAttribution::query()->findOrFail($data->id);

    expect($attached)->not->toBeNull()
        ->and($attached->affiliateProgramId)->toBe((string) $program->getKey())
        ->and($stored->expires_at->greaterThan(CarbonImmutable::now()->addDays(29)))->toBeTrue()
        ->and($stored->last_referred_at->greaterThan(CarbonImmutable::now()->subSeconds(5)))->toBeTrue();
});

test('context program cart attach over a programless-link cookie attribution clears the link', function (): void {
    $programlessLink = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event');
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $programlessLink->getKey(), 'ip_address' => '203.0.113.35'],
        'eligibility-voucher-cookie',
    );
    $program = programTrackingProgram();

    $cart = app('cart')->getCurrentCart();
    $attached = app(CartAttribution::class)->attach((string) $this->affiliate->getKey(), $cart, [
        'cookie_value' => 'eligibility-voucher-cookie',
        'affiliate_program_id' => $program->getKey(),
    ]);

    $stored = AffiliateAttribution::query()->findOrFail($data->id);

    expect($attached)->not->toBeNull()
        ->and($stored->affiliate_program_id)->toBe((string) $program->getKey())
        ->and($stored->affiliate_link_id)->toBeNull();
});

test('eligibility requires exact link and program identity when a link is supplied', function (): void {
    $program = programTrackingProgram();
    $otherProgram = programTrackingProgram();
    $otherLink = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/other', [
        'program_id' => $otherProgram->getKey(),
    ]);
    $guard = app(TrackingProgramGuard::class);
    $connectionId = spl_object_id((new AffiliateProgram)->getConnection());

    expect($guard->isEligibleForTracking((string) $this->affiliate->getKey(), (string) $program->getKey(), CarbonImmutable::now()))->toBeTrue()
        ->and($guard->isEligibleForTracking((string) $this->affiliate->getKey(), (string) $program->getKey(), CarbonImmutable::now(), (string) $otherLink->getKey()))->toBeFalse()
        ->and(fn () => DB::transaction(fn () => $guard->lockEligibleForTracking((string) $this->affiliate->getKey(), (string) $program->getKey(), $connectionId, CarbonImmutable::now(), (string) $otherLink->getKey())))
        ->toThrow(AuthorizationException::class);
});

test('locked program reference confirms a programless link identity', function (): void {
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event');
    $program = programTrackingProgram();
    $reader = app(TrackingLinkReader::class);
    $connectionId = spl_object_id((new AffiliateProgram)->getConnection());

    $reference = DB::transaction(static fn () => $reader->lockProgramReference((string) $link->getKey(), $connectionId));

    expect($reference)->not->toBeNull()
        ->and($reference->affiliateId)->toBe((string) $this->affiliate->getKey())
        ->and($reference->programId)->toBeNull()
        ->and($reference->externalReferralParameter)->toBeNull()
        ->and($reference->deactivatedAt)->toBeNull();

    $link->update(['program_id' => $program->getKey()]);

    $updated = DB::transaction(static fn () => $reader->lockProgramReference((string) $link->getKey(), $connectionId));

    expect($updated?->programId)->toBe((string) $program->getKey());
});

test('historical attribution keeps its persisted program after the link is retargeted', function (): void {
    $programA = programTrackingProgram(['cookie_lifetime_days' => 30]);
    $programB = programTrackingProgram(['cookie_lifetime_days' => 7]);
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $programA->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'subject_key' => 'event:eligibility-historical', 'ip_address' => '203.0.113.41'],
        'eligibility-historical-cookie',
    );

    app(UpdateTrackingLink::class)->handle((string) $link->getKey(), [
        'program_id' => $programB->getKey(),
    ]);

    $touched = app(AttributionActivity::class)->touch('eligibility-historical-cookie');

    expect($touched)->not->toBeNull()
        ->and($touched->expiresAt->greaterThan(CarbonImmutable::now()->addDays(29)))->toBeTrue();

    $outcome = app(OutcomePosting::class)->post(
        attributionId: (string) $data->id,
        conversionType: 'event_checkin',
        businessKey: 'eligibility-outcome:historical-retarget',
        payload: ['dispatch_event' => false],
    );

    expect($outcome->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and(AffiliateConversion::query()->findOrFail($outcome->conversion->id)->affiliate_program_id)->toBe((string) $programA->getKey());

    $conversion = app(CartConversionRecording::class)->recordForOrderPayload([
        'affiliate_attribution_id' => (string) $data->id,
        'idempotency_key' => 'eligibility-historical-conv',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ]);

    expect($conversion)->not->toBeNull()
        ->and(AffiliateConversion::query()->findOrFail($conversion->id)->affiliate_program_id)->toBe((string) $programA->getKey());
});

test('attributed outcome rejects occurrence at or after attribution expiry but replay remains valid', function (): void {
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['subject_key' => 'event:eligibility-expiry', 'ip_address' => '203.0.113.42'],
        'eligibility-outcome-expiry-cookie',
    );
    AffiliateAttribution::query()->whereKey($data->id)->update(['expires_at' => CarbonImmutable::now()->addDay()]);
    $storedExpiry = AffiliateAttribution::query()->findOrFail($data->id)->expires_at;

    $first = app(OutcomePosting::class)->post(
        attributionId: (string) $data->id,
        conversionType: 'event_checkin',
        businessKey: 'eligibility-outcome:expiry',
        payload: ['dispatch_event' => false, 'occurred_at' => CarbonImmutable::now()->subHour()],
    );

    $replay = app(OutcomePosting::class)->post(
        attributionId: (string) $data->id,
        conversionType: 'event_checkin',
        businessKey: 'eligibility-outcome:expiry',
        payload: ['dispatch_event' => false, 'occurred_at' => $storedExpiry],
    );

    expect($first->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and($replay->disposition)->toBe(AffiliateOutcomeDisposition::Replayed)
        ->and($replay->conversion?->id)->toBe($first->conversion?->id)
        ->and(fn () => app(OutcomePosting::class)->post(
            attributionId: (string) $data->id,
            conversionType: 'event_checkin',
            businessKey: 'eligibility-outcome:expiry-new',
            payload: ['dispatch_event' => false, 'occurred_at' => $storedExpiry],
        ))->toThrow(InvalidArgumentException::class)
        ->and(AffiliateConversion::query()->count())->toBe(1);
});

test('outcome fails closed when the attribution is rebound under lock', function (): void {
    $programA = programTrackingProgram();
    $programB = programTrackingProgram();
    $affiliateId = (string) $this->affiliate->getKey();
    $attributionId = (string) Str::uuid();

    $record = fn (?string $programId): AttributionConversionRecord => new AttributionConversionRecord(
        id: $attributionId,
        affiliateId: $affiliateId,
        affiliateCode: $this->affiliate->code,
        affiliateLinkId: null,
        affiliateProgramId: $programId,
        subjectType: 'event',
        subjectKey: 'event:eligibility-rebind',
        subjectId: null,
        subjectInstance: 'default',
        subjectTitleSnapshot: null,
        voucherCode: null,
        commissionOverride: null,
        uplineLevels: null,
        channel: null,
        origin: null,
        sharerUserId: null,
        ownerType: null,
        ownerId: null,
        lastReferredAt: CarbonImmutable::now(),
        expiresAt: CarbonImmutable::now()->addDays(30),
    );

    $reader = Mockery::mock(AttributionConversionReader::class);
    $reader->shouldReceive('forOutcome')->once()->andReturn($record((string) $programA->getKey()));
    $reader->shouldReceive('lockForOutcome')->once()->andReturn($record((string) $programB->getKey()));
    app()->instance(AttributionConversionReader::class, $reader);

    expect(fn () => app(OutcomePosting::class)->post(
        attributionId: $attributionId,
        conversionType: 'event_checkin',
        businessKey: 'eligibility-outcome:rebind',
        payload: ['dispatch_event' => false],
    ))->toThrow(InvalidArgumentException::class)
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

test('conversion fails closed when the attribution is rebound under lock', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'subject_key' => 'event:eligibility-conv-rebind', 'ip_address' => '203.0.113.43'],
        'eligibility-conv-rebind-cookie',
    );

    $stale = new AttributionConversionRecord(
        id: (string) $data->id,
        affiliateId: (string) $this->affiliate->getKey(),
        affiliateCode: $this->affiliate->code,
        affiliateLinkId: (string) $link->getKey(),
        affiliateProgramId: (string) $program->getKey(),
        subjectType: 'event',
        subjectKey: 'event:eligibility-conv-rebind',
        subjectId: null,
        subjectInstance: 'default',
        subjectTitleSnapshot: null,
        voucherCode: null,
        commissionOverride: null,
        uplineLevels: null,
        channel: null,
        origin: null,
        sharerUserId: null,
        ownerType: null,
        ownerId: null,
        lastReferredAt: CarbonImmutable::now(),
        expiresAt: CarbonImmutable::now()->addDays(30),
    );
    $rebound = new AttributionConversionRecord(
        id: (string) $data->id,
        affiliateId: (string) $this->affiliate->getKey(),
        affiliateCode: $this->affiliate->code,
        affiliateLinkId: (string) $link->getKey(),
        affiliateProgramId: (string) Str::uuid(),
        subjectType: 'event',
        subjectKey: 'event:eligibility-conv-rebind',
        subjectId: null,
        subjectInstance: 'default',
        subjectTitleSnapshot: null,
        voucherCode: null,
        commissionOverride: null,
        uplineLevels: null,
        channel: null,
        origin: null,
        sharerUserId: null,
        ownerType: null,
        ownerId: null,
        lastReferredAt: CarbonImmutable::now(),
        expiresAt: CarbonImmutable::now()->addDays(30),
    );

    $reader = Mockery::mock(AttributionConversionReader::class);
    $reader->shouldReceive('forConversion')->andReturn($stale);
    $reader->shouldReceive('lockForConversionById')->once()->andReturn($rebound);
    $reader->shouldReceive('evidence')->andReturn(null);
    app()->instance(AttributionConversionReader::class, $reader);

    $recorded = app(CartConversionRecording::class)->recordForOrderPayload([
        'affiliate_attribution_id' => (string) $data->id,
        'idempotency_key' => 'eligibility-conv-rebind-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ]);

    expect($recorded)->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

test('standalone conversion canonicalizes the payload link and rejects conflicts', function (): void {
    $program = programTrackingProgram();
    $otherProgram = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $base = [
        'affiliate_id' => (string) $this->affiliate->getKey(),
        'affiliate_link_id' => $link->getKey(),
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ];
    $recorder = app(CartConversionRecording::class);

    $recorded = $recorder->recordForOrderPayload([...$base, 'idempotency_key' => 'eligibility-link-conv-1']);

    expect($recorded)->not->toBeNull()
        ->and(AffiliateConversion::query()->findOrFail($recorded->id)->affiliate_program_id)->toBe((string) $program->getKey())
        ->and(AffiliateConversion::query()->findOrFail($recorded->id)->affiliate_link_id)->toBe((string) $link->getKey());

    expect(fn () => $recorder->recordForOrderPayload([...$base, 'idempotency_key' => 'eligibility-link-conv-2', 'affiliate_program_id' => $otherProgram->getKey()]))
        ->toThrow(InvalidArgumentException::class);

    $otherAffiliate = Affiliate::create([
        'code' => 'ELIG-LINK-OTHER',
        'name' => 'Link Other Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $foreignLink = app(CreateTrackingLink::class)->handle((string) $otherAffiliate->getKey(), 'https://example.test/foreign');

    expect(fn () => $recorder->recordForOrderPayload([...$base, 'idempotency_key' => 'eligibility-link-conv-3', 'affiliate_link_id' => $foreignLink->getKey()]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $recorder->recordForOrderPayload([...$base, 'idempotency_key' => 'eligibility-link-conv-4', 'affiliate_link_id' => (string) Str::uuid()]))
        ->toThrow(InvalidArgumentException::class);

    $programlessLink = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/programless');
    $derived = $recorder->recordForOrderPayload([...$base, 'idempotency_key' => 'eligibility-link-conv-5', 'affiliate_link_id' => $programlessLink->getKey(), 'affiliate_program_id' => $program->getKey()]);

    expect($derived)->not->toBeNull()
        ->and(AffiliateConversion::query()->findOrFail($derived->id)->affiliate_program_id)->toBe((string) $program->getKey())
        ->and(AffiliateConversion::query()->findOrFail($derived->id)->affiliate_link_id)->toBe((string) $programlessLink->getKey());

    $link->update(['deactivated_at' => CarbonImmutable::now()]);

    expect(fn () => $recorder->recordForOrderPayload([...$base, 'idempotency_key' => 'eligibility-link-conv-6']))
        ->toThrow(InvalidArgumentException::class)
        ->and(AffiliateConversion::query()->count())->toBe(2);
});

test('multi-touch conversions require every allocated beneficiary to be program eligible', function (): void {
    $program = programTrackingProgram([
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
    ]);
    programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey());

    $other = Affiliate::create([
        'code' => 'ELIG-MULTI-OTHER',
        'name' => 'Multi Other Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);

    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'subject_key' => 'event:eligibility-multi', 'ip_address' => '203.0.113.44'],
        'eligibility-multi-cookie',
    );

    $distribution = Mockery::mock(AttributionDistribution::class);
    $distribution->shouldReceive('distribute')->andReturn([(string) $this->affiliate->getKey() => 0.5, (string) $other->getKey() => 0.5]);
    app()->instance(AttributionDistribution::class, $distribution);

    $payload = [
        'affiliate_attribution_id' => (string) $data->id,
        'idempotency_key' => 'eligibility-multi-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ];

    expect(app(CartConversionRecording::class)->recordForOrderPayload($payload))->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(0);

    programTrackingMembership((string) $other->getKey(), (string) $program->getKey());

    $recorded = app(CartConversionRecording::class)->recordForOrderPayload([...$payload, 'idempotency_key' => 'eligibility-multi-2']);

    expect($recorded)->not->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(2)
        ->and(AffiliateConversion::query()->whereKey($recorded->id)->value('affiliate_link_id'))->toBe((string) $link->getKey())
        ->and(AffiliateConversion::query()->where('affiliate_id', $other->getKey())->value('affiliate_link_id'))->toBeNull()
        ->and(AffiliateConversion::query()->where('affiliate_id', $other->getKey())->value('affiliate_program_id'))->toBe((string) $program->getKey());
});

test('middleware preserves the incoming cookie when a new referral is rejected', function (): void {
    app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['ip_address' => '203.0.113.45'],
        'eligibility-mw-preserve',
    );

    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey(), [
        'status' => MembershipStatus::Suspended,
        'suspended_at' => CarbonImmutable::now(),
    ]);

    $cookieName = (string) config('affiliates.cookies.name', 'affiliate_session');
    $response = $this->withUnencryptedCookie($cookieName, 'eligibility-mw-preserve')
        ->get('/?aff_link=' . $link->getKey());

    $cookie = collect($response->headers->getCookies())->first(static fn ($candidate): bool => $candidate->getName() === $cookieName);

    expect($cookie)->toBeNull();
});

test('link-derived program pricing matches explicit program pricing under a line-pricing policy', function (): void {
    $program = programTrackingProgram();

    $policies = app(ProgramPolicyAdministration::class);
    $versionId = $policies->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'line_pricing' => ['excluded' => ['skus' => ['BLOCKED-SKU']]],
    ]);
    $policies->activate($versionId, CarbonImmutable::now()->subDay());

    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);

    $lines = [
        ['key' => 'l-good', 'sku' => 'GOOD', 'quantity' => 1, 'unit_price_minor' => 10000, 'discount_minor' => 0, 'tax_minor' => 0],
        ['key' => 'l-blocked', 'sku' => 'BLOCKED-SKU', 'quantity' => 1, 'unit_price_minor' => 10000, 'discount_minor' => 0, 'tax_minor' => 0],
    ];
    $base = [
        'affiliate_id' => (string) $this->affiliate->getKey(),
        'conversion_type' => 'purchase',
        'subtotal' => 20000,
        'total' => 20000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
        'lines' => $lines,
        'order_discount_minor' => 0,
        'order_shipping_minor' => 0,
    ];
    $recorder = app(CartConversionRecording::class);

    $explicit = $recorder->recordForOrderPayload([...$base, 'idempotency_key' => 'eligibility-line-explicit', 'affiliate_program_id' => $program->getKey()]);
    $implied = $recorder->recordForOrderPayload([...$base, 'idempotency_key' => 'eligibility-line-implied', 'affiliate_link_id' => $link->getKey()]);

    $explicitRow = AffiliateConversion::query()->findOrFail($explicit->id);
    $impliedRow = AffiliateConversion::query()->findOrFail($implied->id);

    expect($explicit)->not->toBeNull()
        ->and($implied)->not->toBeNull()
        ->and($impliedRow->value_minor)->toBe($explicitRow->value_minor)
        ->and($impliedRow->commission_minor)->toBe($explicitRow->commission_minor)
        ->and($impliedRow->program_policy_version_id)->toBe($versionId)
        ->and($impliedRow->lines->firstWhere('sku', 'BLOCKED-SKU')?->is_eligible)->toBeFalse();
});

test('touch fails closed for a deactivated or missing historical link', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.51'],
        'eligibility-touch-deactivated-cookie',
    );

    $link->update(['deactivated_at' => CarbonImmutable::now()]);

    expect(app(AttributionActivity::class)->touch('eligibility-touch-deactivated-cookie'))->toBeNull();
});

test('touch fails closed when the historical link row is missing', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.52'],
        'eligibility-touch-missing-cookie',
    );

    $link->delete();

    expect(app(AttributionActivity::class)->touch('eligibility-touch-missing-cookie'))->toBeNull();
});

test('touch fails closed when the historical link belongs to another affiliate', function (): void {
    $program = programTrackingProgram();
    $other = Affiliate::create([
        'code' => 'ELIG-TOUCH-FOREIGN',
        'name' => 'Touch Foreign Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $foreignLink = app(CreateTrackingLink::class)->handle((string) $other->getKey(), 'https://example.test/foreign', [
        'program_id' => $program->getKey(),
    ]);

    AffiliateAttribution::create([
        'affiliate_id' => (string) $this->affiliate->getKey(),
        'affiliate_code' => $this->affiliate->code,
        'affiliate_link_id' => (string) $foreignLink->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'cookie_value' => 'eligibility-touch-foreign-cookie',
        'cart_instance' => 'default',
        'first_seen_at' => CarbonImmutable::now(),
        'last_referred_at' => CarbonImmutable::now(),
        'last_seen_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addDays(30),
    ]);

    expect(app(AttributionActivity::class)->touch('eligibility-touch-foreign-cookie'))->toBeNull();
});

test('conversion requires primary eligibility even when the primary is absent from the distribution', function (): void {
    $program = programTrackingProgram([
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
    ]);
    $membership = programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey());

    $other = Affiliate::create([
        'code' => 'ELIG-PRIMARY-OTHER',
        'name' => 'Primary Other Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    programTrackingMembership((string) $other->getKey(), (string) $program->getKey());

    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'subject_key' => 'event:eligibility-primary', 'ip_address' => '203.0.113.53'],
        'eligibility-primary-cookie',
    );

    $membership->update([
        'status' => MembershipStatus::Suspended,
        'suspended_at' => CarbonImmutable::now(),
    ]);

    $distribution = Mockery::mock(AttributionDistribution::class);
    $distribution->shouldReceive('distribute')->andReturn([(string) $other->getKey() => 1.0]);
    app()->instance(AttributionDistribution::class, $distribution);

    $recorded = app(CartConversionRecording::class)->recordForOrderPayload([
        'affiliate_attribution_id' => (string) $data->id,
        'idempotency_key' => 'eligibility-primary-absent-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ]);

    expect($recorded)->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

test('zero-weight ineligible beneficiaries receive no allocation row', function (): void {
    $program = programTrackingProgram([
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
    ]);
    programTrackingMembership((string) $this->affiliate->getKey(), (string) $program->getKey());

    $other = Affiliate::create([
        'code' => 'ELIG-ZERO-OTHER',
        'name' => 'Zero Other Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);

    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'subject_key' => 'event:eligibility-zero', 'ip_address' => '203.0.113.54'],
        'eligibility-zero-cookie',
    );

    $distribution = Mockery::mock(AttributionDistribution::class);
    $distribution->shouldReceive('distribute')->andReturn([(string) $this->affiliate->getKey() => 1.0, (string) $other->getKey() => 0.0]);
    app()->instance(AttributionDistribution::class, $distribution);

    $recorded = app(CartConversionRecording::class)->recordForOrderPayload([
        'affiliate_attribution_id' => (string) $data->id,
        'idempotency_key' => 'eligibility-zero-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ]);

    expect($recorded)->not->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(1)
        ->and(AffiliateConversion::query()->where('affiliate_id', $other->getKey())->exists())->toBeFalse();
});

test('passive cart attach fails closed for a foreign historical link', function (): void {
    $program = programTrackingProgram();
    $other = Affiliate::create([
        'code' => 'ELIG-ATTACH-FOREIGN',
        'name' => 'Attach Foreign Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $foreignLink = app(CreateTrackingLink::class)->handle((string) $other->getKey(), 'https://example.test/foreign', [
        'program_id' => $program->getKey(),
    ]);

    $attribution = AffiliateAttribution::create([
        'affiliate_id' => (string) $this->affiliate->getKey(),
        'affiliate_code' => $this->affiliate->code,
        'affiliate_link_id' => (string) $foreignLink->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'cookie_value' => 'eligibility-attach-foreign-cookie',
        'cart_instance' => 'default',
        'first_seen_at' => CarbonImmutable::now(),
        'last_referred_at' => CarbonImmutable::now(),
        'last_seen_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addDays(30),
    ]);

    $cart = app('cart')->getCurrentCart();
    $attached = app(CartAttribution::class)->attachFromCookie($cart, 'eligibility-attach-foreign-cookie');

    expect($attached)->toBeNull()
        ->and($attribution->refresh()->cart_identifier)->toBeNull();
});

test('passive cart attach fails closed for a deactivated historical link', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'ip_address' => '203.0.113.61'],
        'eligibility-attach-deactivated-cookie',
    );

    $link->update(['deactivated_at' => CarbonImmutable::now()]);

    $cart = app('cart')->getCurrentCart();
    $attached = app(CartAttribution::class)->attachFromCookie($cart, 'eligibility-attach-deactivated-cookie');

    expect($attached)->toBeNull()
        ->and(AffiliateAttribution::query()->findOrFail($data->id)->cart_identifier)->toBeNull();
});

test('outcome uses locked attribution evidence captured after the beneficiary lock', function (): void {
    $affiliateId = (string) $this->affiliate->getKey();
    $attributionId = (string) Str::uuid();

    $record = fn (?string $subjectKey, ?string $origin): AttributionConversionRecord => new AttributionConversionRecord(
        id: $attributionId,
        affiliateId: $affiliateId,
        affiliateCode: $this->affiliate->code,
        affiliateLinkId: null,
        affiliateProgramId: null,
        subjectType: 'event',
        subjectKey: $subjectKey,
        subjectId: null,
        subjectInstance: 'default',
        subjectTitleSnapshot: null,
        voucherCode: null,
        commissionOverride: null,
        uplineLevels: null,
        channel: null,
        origin: $origin,
        sharerUserId: null,
        ownerType: null,
        ownerId: null,
        lastReferredAt: CarbonImmutable::now(),
        expiresAt: CarbonImmutable::now()->addDays(30),
    );

    $reader = Mockery::mock(AttributionConversionReader::class);
    $reader->shouldReceive('forOutcome')->once()->andReturn($record('event:stale', 'web'));
    $reader->shouldReceive('lockForOutcome')->once()->andReturn($record('event:locked', 'web'));
    $reader->shouldReceive('evidence')->andReturn(null);
    app()->instance(AttributionConversionReader::class, $reader);

    $result = app(OutcomePosting::class)->post(
        attributionId: $attributionId,
        conversionType: 'event_checkin',
        businessKey: 'eligibility-outcome:locked-evidence',
        payload: ['dispatch_event' => false],
    );

    expect($result->disposition)->toBe(AffiliateOutcomeDisposition::Created)
        ->and($result->conversion?->subjectKey)->toBe('event:locked');
});

test('outcome rejects a forbidden origin introduced by the locked attribution', function (): void {
    $affiliateId = (string) $this->affiliate->getKey();
    $attributionId = (string) Str::uuid();

    $record = fn (?string $origin): AttributionConversionRecord => new AttributionConversionRecord(
        id: $attributionId,
        affiliateId: $affiliateId,
        affiliateCode: $this->affiliate->code,
        affiliateLinkId: null,
        affiliateProgramId: null,
        subjectType: 'event',
        subjectKey: 'event:eligibility-origin',
        subjectId: null,
        subjectInstance: 'default',
        subjectTitleSnapshot: null,
        voucherCode: null,
        commissionOverride: null,
        uplineLevels: null,
        channel: null,
        origin: $origin,
        sharerUserId: null,
        ownerType: null,
        ownerId: null,
        lastReferredAt: CarbonImmutable::now(),
        expiresAt: CarbonImmutable::now()->addDays(30),
    );

    $reader = Mockery::mock(AttributionConversionReader::class);
    $reader->shouldReceive('forOutcome')->once()->andReturn($record('web'));
    $reader->shouldReceive('lockForOutcome')->once()->andReturn($record(VerifiedServicePosting::SOURCE));
    app()->instance(AttributionConversionReader::class, $reader);

    expect(fn () => app(OutcomePosting::class)->post(
        attributionId: $attributionId,
        conversionType: 'event_checkin',
        businessKey: 'eligibility-outcome:locked-origin',
        payload: ['dispatch_event' => false],
    ))->toThrow(InvalidArgumentException::class)
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

test('conversion rejects payload program and link conflicts with the persisted attribution', function (): void {
    $program = programTrackingProgram();
    $otherProgram = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $otherLink = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/other', [
        'program_id' => $otherProgram->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'subject_key' => 'event:eligibility-conflict', 'ip_address' => '203.0.113.62'],
        'eligibility-conflict-cookie',
    );

    $base = [
        'affiliate_attribution_id' => (string) $data->id,
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ];
    $recorder = app(CartConversionRecording::class);

    expect(fn () => $recorder->recordForOrderPayload([...$base, 'idempotency_key' => 'eligibility-conflict-1', 'affiliate_program_id' => $otherProgram->getKey()]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $recorder->recordForOrderPayload([...$base, 'idempotency_key' => 'eligibility-conflict-2', 'affiliate_link_id' => $otherLink->getKey()]))
        ->toThrow(InvalidArgumentException::class)
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

test('attributed conversion rejects a supplied program on a programless attribution and allows programless recording', function (): void {
    $program = programTrackingProgram();
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['subject_key' => 'event:eligibility-programless', 'ip_address' => '203.0.113.71'],
        'eligibility-programless-cookie',
    );

    $base = [
        'affiliate_attribution_id' => (string) $data->id,
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ];
    $recorder = app(CartConversionRecording::class);

    expect(fn () => $recorder->recordForOrderPayload([...$base, 'idempotency_key' => 'eligibility-programless-1', 'affiliate_program_id' => $program->getKey()]))
        ->toThrow(InvalidArgumentException::class)
        ->and(AffiliateConversion::query()->count())->toBe(0);

    $recorded = $recorder->recordForOrderPayload([...$base, 'idempotency_key' => 'eligibility-programless-2']);

    expect($recorded)->not->toBeNull()
        ->and(AffiliateConversion::query()->findOrFail($recorded->id)->affiliate_program_id)->toBeNull();
});

test('explicit attribution expired now but valid at occurrence still records with its persisted program', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'subject_key' => 'event:eligibility-occurrence', 'ip_address' => '203.0.113.72'],
        'eligibility-occurrence-cookie',
    );

    $expiry = CarbonImmutable::now()->subDay();
    AffiliateAttribution::query()->whereKey($data->id)->update(['expires_at' => $expiry]);

    $recorded = app(CartConversionRecording::class)->recordForOrderPayload([
        'affiliate_attribution_id' => (string) $data->id,
        'idempotency_key' => 'eligibility-occurrence-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => $expiry->subHour(),
    ]);

    expect($recorded)->not->toBeNull()
        ->and(AffiliateConversion::query()->findOrFail($recorded->id)->affiliate_program_id)->toBe((string) $program->getKey());
});

test('explicit attribution at or after expiry is rejected without fallthrough', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'subject_key' => 'event:eligibility-expired', 'ip_address' => '203.0.113.73'],
        'eligibility-expired-cookie',
    );

    $expiry = CarbonImmutable::now()->subDay();
    AffiliateAttribution::query()->whereKey($data->id)->update(['expires_at' => $expiry]);

    $recorded = app(CartConversionRecording::class)->recordForOrderPayload([
        'affiliate_attribution_id' => (string) $data->id,
        'affiliate_id' => (string) $this->affiliate->getKey(),
        'idempotency_key' => 'eligibility-expired-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => $expiry,
    ]);

    expect($recorded)->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

test('explicit missing attribution fails closed without affiliate or assignment fallthrough', function (): void {
    $assignmentId = app(CustomerAssignmentAdministration::class)->assign(
        (string) $this->affiliate->getKey(),
        null,
        'user',
        'eligibility-missing-customer',
        ['consent' => ['given_at' => '2026-01-01T00:00:00Z', 'source' => 'checkout']],
    );

    $recorded = app(CartConversionRecording::class)->recordForOrderPayload([
        'affiliate_attribution_id' => (string) Str::uuid(),
        'affiliate_id' => (string) $this->affiliate->getKey(),
        'customer_type' => 'user',
        'customer_id' => 'eligibility-missing-customer',
        'idempotency_key' => 'eligibility-missing-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ]);

    expect($recorded)->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(0)
        ->and(AffiliateCustomerAssignment::query()->findOrFail($assignmentId)->conversions_used)->toBe(0);
});

test('link-derived program cannot consume a programless customer assignment', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $assignmentId = app(CustomerAssignmentAdministration::class)->assign(
        (string) $this->affiliate->getKey(),
        null,
        'user',
        'eligibility-scope-customer',
        ['consent' => ['given_at' => '2026-01-01T00:00:00Z', 'source' => 'checkout']],
    );

    expect(fn () => app(CartConversionRecording::class)->recordForOrderPayload([
        'affiliate_link_id' => $link->getKey(),
        'customer_type' => 'user',
        'customer_id' => 'eligibility-scope-customer',
        'idempotency_key' => 'eligibility-scope-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ]))->toThrow(LogicException::class)
        ->and(AffiliateConversion::query()->count())->toBe(0)
        ->and(AffiliateCustomerAssignment::query()->findOrFail($assignmentId)->conversions_used)->toBe(0);
});

test('cart-discovered attribution rejects occurrence at expiry', function (): void {
    $program = programTrackingProgram();
    $link = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/event', [
        'program_id' => $program->getKey(),
    ]);
    $data = app(AttributionTracking::class)->track(
        $this->affiliate->code,
        ['affiliate_link_id' => $link->getKey(), 'subject_key' => 'event:eligibility-cart-expiry', 'ip_address' => '203.0.113.81'],
        'eligibility-cart-expiry-cookie',
    );

    $cart = app('cart')->getCurrentCart();
    app(CartAttribution::class)->attachFromCookie($cart, 'eligibility-cart-expiry-cookie');

    $storedExpiry = AffiliateAttribution::query()->findOrFail($data->id)->expires_at;

    $recorded = app(CartConversionRecording::class)->record($cart, [
        'idempotency_key' => 'eligibility-cart-expiry-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => $storedExpiry,
    ]);

    expect($recorded)->toBeNull()
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

test('standalone recording ignores an unrelated unbound attribution', function (): void {
    $program = programTrackingProgram();
    $other = Affiliate::create([
        'code' => 'ELIG-UNBOUND-OTHER',
        'name' => 'Unbound Other Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    programTrackingMembership((string) $other->getKey(), (string) $program->getKey());
    $otherLink = app(CreateTrackingLink::class)->handle((string) $other->getKey(), 'https://example.test/other', [
        'program_id' => $program->getKey(),
    ]);
    app(AttributionTracking::class)->track(
        $other->code,
        ['affiliate_link_id' => $otherLink->getKey(), 'ip_address' => '203.0.113.82'],
        'eligibility-unbound-cookie',
    );

    $base = [
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ];
    $recorder = app(CartConversionRecording::class);

    expect($recorder->recordForOrderPayload([...$base, 'idempotency_key' => 'eligibility-unbound-0']))->toBeNull();

    $ownLink = app(CreateTrackingLink::class)->handle((string) $this->affiliate->getKey(), 'https://example.test/own');
    $recorded = $recorder->recordForOrderPayload([...$base, 'affiliate_id' => (string) $this->affiliate->getKey(), 'affiliate_link_id' => $ownLink->getKey(), 'idempotency_key' => 'eligibility-unbound-1']);

    expect($recorded)->not->toBeNull()
        ->and($recorded->affiliateId)->toBe((string) $this->affiliate->getKey())
        ->and(AffiliateConversion::query()->findOrFail($recorded->id)->affiliate_program_id)->toBeNull();
});

test('malformed explicit attribution identifiers are rejected', function (): void {
    $base = [
        'affiliate_id' => (string) $this->affiliate->getKey(),
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now(),
    ];
    $recorder = app(CartConversionRecording::class);

    expect(fn () => $recorder->recordForOrderPayload([...$base, 'affiliate_attribution_id' => 'not-a-uuid', 'idempotency_key' => 'eligibility-malformed-1']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $recorder->recordForOrderPayload([...$base, 'affiliate_attribution_id' => '', 'idempotency_key' => 'eligibility-malformed-2']))
        ->toThrow(InvalidArgumentException::class)
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

test('explicit global attribution records from a tenant context', function (): void {
    $previousOwnerEnabled = config('affiliates.owner.enabled');
    $previousIncludeGlobal = config('affiliates.owner.include_global');
    $previousAutoAssign = config('affiliates.owner.auto_assign_on_create');

    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => true,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);

    try {
        $tenant = User::query()->create([
            'name' => 'Global Attribution Tenant',
            'email' => 'eligibility-global-tenant@example.com',
            'password' => 'secret',
        ]);

        $affiliate = OwnerContext::withOwner(null, fn () => Affiliate::create([
            'code' => 'ELIG-GLOBAL',
            'name' => 'Global Attribution Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ]));
        $program = OwnerContext::withOwner(null, fn () => programTrackingProgram());
        $link = OwnerContext::withOwner(null, fn () => AffiliateLink::create([
            'affiliate_id' => (string) $affiliate->getKey(),
            'program_id' => (string) $program->getKey(),
            'destination_url' => 'https://example.com/event',
            'tracking_url' => 'https://example.com/go/global',
        ]));
        $attribution = OwnerContext::withOwner(null, fn () => AffiliateAttribution::create([
            'affiliate_id' => (string) $affiliate->getKey(),
            'affiliate_code' => $affiliate->code,
            'affiliate_link_id' => (string) $link->getKey(),
            'affiliate_program_id' => (string) $program->getKey(),
            'subject_key' => 'event:eligibility-global',
            'cookie_value' => 'eligibility-global-cookie',
            'cart_instance' => 'default',
            'first_seen_at' => CarbonImmutable::now(),
            'last_referred_at' => CarbonImmutable::now(),
            'last_seen_at' => CarbonImmutable::now(),
            'expires_at' => CarbonImmutable::now()->addDays(30),
        ]));

        $recorded = OwnerContext::withOwner($tenant, fn () => app(CartConversionRecording::class)->recordForOrderPayload([
            'affiliate_attribution_id' => (string) $attribution->getKey(),
            'idempotency_key' => 'eligibility-global-1',
            'conversion_type' => 'purchase',
            'subtotal' => 10000,
            'total' => 10000,
            'commission_currency' => 'MYR',
            'occurred_at' => CarbonImmutable::now(),
        ]));

        expect($recorded)->not->toBeNull()
            ->and(AffiliateConversion::query()->findOrFail($recorded->id)->affiliate_program_id)->toBe((string) $program->getKey())
            ->and(AffiliateConversion::query()->findOrFail($recorded->id)->owner_type)->toBeNull();
    } finally {
        config([
            'affiliates.owner.enabled' => $previousOwnerEnabled,
            'affiliates.owner.include_global' => $previousIncludeGlobal,
            'affiliates.owner.auto_assign_on_create' => $previousAutoAssign,
        ]);
    }
});

test('explicit foreign attribution is invisible to a tenant conversion', function (): void {
    $previousOwnerEnabled = config('affiliates.owner.enabled');
    $previousIncludeGlobal = config('affiliates.owner.include_global');
    $previousAutoAssign = config('affiliates.owner.auto_assign_on_create');

    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => true,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);

    try {
        $ownerA = User::query()->create([
            'name' => 'Foreign Attribution Owner A',
            'email' => 'eligibility-foreign-a@example.com',
            'password' => 'secret',
        ]);
        $ownerB = User::query()->create([
            'name' => 'Foreign Attribution Owner B',
            'email' => 'eligibility-foreign-b@example.com',
            'password' => 'secret',
        ]);

        $affiliateB = OwnerContext::withOwner($ownerB, fn () => Affiliate::create([
            'code' => 'ELIG-FOREIGN-B',
            'name' => 'Foreign Attribution Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ]));
        $programB = OwnerContext::withOwner($ownerB, fn () => programTrackingProgram());
        $attributionB = OwnerContext::withOwner($ownerB, fn () => AffiliateAttribution::create([
            'affiliate_id' => (string) $affiliateB->getKey(),
            'affiliate_code' => $affiliateB->code,
            'affiliate_program_id' => (string) $programB->getKey(),
            'subject_key' => 'event:eligibility-foreign',
            'cookie_value' => 'eligibility-foreign-cookie',
            'cart_instance' => 'default',
            'first_seen_at' => CarbonImmutable::now(),
            'last_referred_at' => CarbonImmutable::now(),
            'last_seen_at' => CarbonImmutable::now(),
            'expires_at' => CarbonImmutable::now()->addDays(30),
        ]));

        $recorded = OwnerContext::withOwner($ownerA, fn () => app(CartConversionRecording::class)->recordForOrderPayload([
            'affiliate_attribution_id' => (string) $attributionB->getKey(),
            'affiliate_id' => (string) $affiliateB->getKey(),
            'idempotency_key' => 'eligibility-foreign-1',
            'conversion_type' => 'purchase',
            'subtotal' => 10000,
            'total' => 10000,
            'commission_currency' => 'MYR',
            'occurred_at' => CarbonImmutable::now(),
        ]));

        expect($recorded)->toBeNull()
            ->and(AffiliateConversion::query()->withoutGlobalScopes()->where('affiliate_attribution_id', $attributionB->getKey())->count())->toBe(0);
    } finally {
        config([
            'affiliates.owner.enabled' => $previousOwnerEnabled,
            'affiliates.owner.include_global' => $previousIncludeGlobal,
            'affiliates.owner.auto_assign_on_create' => $previousAutoAssign,
        ]);
    }
});

test('global standalone outcome records from a tenant context while foreign affiliates remain invisible', function (): void {
    $previousOwnerEnabled = config('affiliates.owner.enabled');
    $previousIncludeGlobal = config('affiliates.owner.include_global');
    $previousAutoAssign = config('affiliates.owner.auto_assign_on_create');

    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => true,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);

    try {
        $tenant = User::query()->create([
            'name' => 'Global Outcome Tenant',
            'email' => 'eligibility-global-outcome-tenant@example.com',
            'password' => 'secret',
        ]);
        $otherTenant = User::query()->create([
            'name' => 'Global Outcome Other Tenant',
            'email' => 'eligibility-global-outcome-other@example.com',
            'password' => 'secret',
        ]);

        $globalAffiliate = OwnerContext::withOwner(null, fn () => Affiliate::create([
            'code' => 'ELIG-GLOBAL-OUTCOME',
            'name' => 'Global Outcome Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ]));
        $globalProgram = OwnerContext::withOwner(null, fn () => programTrackingProgram());

        $result = OwnerContext::withOwner($tenant, fn () => app(OutcomePosting::class)->post(
            null,
            'signup',
            'eligibility-outcome:global-standalone',
            [
                'dispatch_event' => false,
                'affiliate_program_id' => $globalProgram->getKey(),
                'subject_key' => 'user:eligibility-global',
                'origin' => 'host_signal',
            ],
            (string) $globalAffiliate->getKey(),
        ));

        expect($result->disposition)->toBe(AffiliateOutcomeDisposition::Created)
            ->and($result->conversion?->affiliateProgramId)->toBe((string) $globalProgram->getKey());

        $foreignAffiliate = OwnerContext::withOwner($otherTenant, fn () => Affiliate::create([
            'code' => 'ELIG-FOREIGN-OUTCOME',
            'name' => 'Foreign Outcome Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ]));
        $foreignProgram = OwnerContext::withOwner($otherTenant, fn () => programTrackingProgram());

        $foreignResult = OwnerContext::withOwner($tenant, fn () => app(OutcomePosting::class)->post(
            null,
            'signup',
            'eligibility-outcome:foreign-standalone',
            [
                'dispatch_event' => false,
                'affiliate_program_id' => $foreignProgram->getKey(),
                'subject_key' => 'user:eligibility-foreign',
                'origin' => 'host_signal',
            ],
            (string) $foreignAffiliate->getKey(),
        ));

        expect($foreignResult->disposition)->toBe(AffiliateOutcomeDisposition::NoAffiliate)
            ->and(AffiliateConversion::query()->withoutGlobalScopes()->where('affiliate_id', $foreignAffiliate->getKey())->count())->toBe(0);
    } finally {
        config([
            'affiliates.owner.enabled' => $previousOwnerEnabled,
            'affiliates.owner.include_global' => $previousIncludeGlobal,
            'affiliates.owner.auto_assign_on_create' => $previousAutoAssign,
        ]);
    }
});

test('outcome idempotency replays across tenant and global beneficiaries within caller scope', function (): void {
    $previousOwnerEnabled = config('affiliates.owner.enabled');
    $previousIncludeGlobal = config('affiliates.owner.include_global');
    $previousAutoAssign = config('affiliates.owner.auto_assign_on_create');

    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => true,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);

    try {
        $tenant = User::query()->create([
            'name' => 'Idempotency Scope Tenant',
            'email' => 'eligibility-idempotency-tenant@example.com',
            'password' => 'secret',
        ]);
        $otherTenant = User::query()->create([
            'name' => 'Idempotency Scope Other Tenant',
            'email' => 'eligibility-idempotency-other@example.com',
            'password' => 'secret',
        ]);

        $localAffiliate = OwnerContext::withOwner($tenant, fn () => Affiliate::create([
            'code' => 'ELIG-IDEMP-LOCAL',
            'name' => 'Idempotency Local Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ]));
        $globalAffiliate = OwnerContext::withOwner(null, fn () => Affiliate::create([
            'code' => 'ELIG-IDEMP-GLOBAL',
            'name' => 'Idempotency Global Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ]));
        $foreignAffiliate = OwnerContext::withOwner($otherTenant, fn () => Affiliate::create([
            'code' => 'ELIG-IDEMP-FOREIGN',
            'name' => 'Idempotency Foreign Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ]));

        $post = static function (string $businessKey, Affiliate $affiliate) use ($tenant): mixed {
            return OwnerContext::withOwner($tenant, fn () => app(OutcomePosting::class)->post(
                null,
                'signup',
                $businessKey,
                [
                    'dispatch_event' => false,
                    'subject_key' => 'user:eligibility-idempotency',
                    'origin' => 'host_signal',
                ],
                (string) $affiliate->getKey(),
            ));
        };

        $local = $post('eligibility-idempotency:tenant-first', $localAffiliate);
        $globalRetry = $post('eligibility-idempotency:tenant-first', $globalAffiliate);

        expect($local->disposition)->toBe(AffiliateOutcomeDisposition::Created)
            ->and($globalRetry->disposition)->toBe(AffiliateOutcomeDisposition::Replayed)
            ->and($globalRetry->conversion?->id)->toBe($local->conversion?->id)
            ->and($globalRetry->conversion?->affiliateId)->toBe((string) $localAffiliate->getKey())
            ->and(AffiliateConversion::query()->withoutGlobalScopes()->count())->toBe(1);

        $global = $post('eligibility-idempotency:global-first', $globalAffiliate);
        $localRetry = $post('eligibility-idempotency:global-first', $localAffiliate);

        expect($global->disposition)->toBe(AffiliateOutcomeDisposition::Created)
            ->and($localRetry->disposition)->toBe(AffiliateOutcomeDisposition::Replayed)
            ->and($localRetry->conversion?->id)->toBe($global->conversion?->id)
            ->and(AffiliateConversion::query()->withoutGlobalScopes()->count())->toBe(2);

        $foreign = OwnerContext::withOwner($otherTenant, fn () => app(OutcomePosting::class)->post(
            null,
            'signup',
            'eligibility-idempotency:foreign',
            [
                'dispatch_event' => false,
                'subject_key' => 'user:eligibility-idempotency-foreign',
                'origin' => 'host_signal',
            ],
            (string) $foreignAffiliate->getKey(),
        ));

        expect($foreign->disposition)->toBe(AffiliateOutcomeDisposition::Created)
            ->and(fn () => $post('eligibility-idempotency:foreign', $localAffiliate))
            ->toThrow(QueryException::class)
            ->and(AffiliateConversion::query()->withoutGlobalScopes()->where('affiliate_id', $localAffiliate->getKey())->count())->toBe(1)
            ->and(AffiliateConversion::query()->withoutGlobalScopes()->where('affiliate_id', $foreignAffiliate->getKey())->count())->toBe(1);
    } finally {
        config([
            'affiliates.owner.enabled' => $previousOwnerEnabled,
            'affiliates.owner.include_global' => $previousIncludeGlobal,
            'affiliates.owner.auto_assign_on_create' => $previousAutoAssign,
        ]);
    }
});

test('standalone outcome rejects a cross-owner program', function (): void {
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
            'name' => 'Eligibility Owner A',
            'email' => 'eligibility-owner-a@example.com',
            'password' => 'secret',
        ]);
        $ownerB = User::query()->create([
            'name' => 'Eligibility Owner B',
            'email' => 'eligibility-owner-b@example.com',
            'password' => 'secret',
        ]);

        $affiliateA = OwnerContext::withOwner($ownerA, fn () => Affiliate::create([
            'code' => 'ELIG-OWNER-A',
            'name' => 'Eligibility Owner A Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ]));

        $programB = OwnerContext::withOwner($ownerB, fn () => programTrackingProgram());

        OwnerContext::withOwner($ownerA, function () use ($affiliateA, $programB): void {
            expect(fn () => app(OutcomePosting::class)->post(
                null,
                'signup',
                'eligibility-outcome:cross-owner',
                [
                    'dispatch_event' => false,
                    'affiliate_program_id' => $programB->getKey(),
                    'subject_key' => 'user:eligibility-cross-owner',
                    'origin' => 'host_signal',
                ],
                (string) $affiliateA->getKey(),
            ))->toThrow(InvalidArgumentException::class);
        });
    } finally {
        config([
            'affiliates.owner.enabled' => $previousOwnerEnabled,
            'affiliates.owner.include_global' => $previousIncludeGlobal,
            'affiliates.owner.auto_assign_on_create' => $previousAutoAssign,
        ]);
    }
});
