<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\AttributionDistribution;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentReader;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentRemovalGuard;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateRemoval;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active;
use AIArmada\Affiliates\States\Disabled;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function assignmentAffiliate(string $code): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => "Assignment Test {$code}",
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function consentEvidence(): array
{
    return ['given_at' => '2026-01-01T00:00:00Z', 'source' => 'checkout'];
}

function assignmentRenewalProgram(string $slug): AffiliateProgram
{
    return AffiliateProgram::create([
        'name' => "Assignment Renewal {$slug}",
        'slug' => $slug . '-' . uniqid(),
        'status' => 'active',
        'visibility' => 'public',
        'requires_approval' => false,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'USD',
    ]);
}

function assignmentRenewalMembership(Affiliate $affiliate, AffiliateProgram $program): AffiliateProgramMembership
{
    $now = CarbonImmutable::now();

    return AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => 'approved',
        'applied_at' => $now->subDays(2),
        'approved_at' => $now->subDay(),
    ]);
}

test('customer assignments require consent evidence and reject conflicts', function (): void {
    $admin = app(CustomerAssignmentAdministration::class);
    $affiliate = assignmentAffiliate('CUST01');

    expect(fn () => $admin->assign((string) $affiliate->getKey(), null, 'user', 'cust-1'))
        ->toThrow(InvalidArgumentException::class);

    $id = $admin->assign((string) $affiliate->getKey(), null, 'user', 'cust-1', ['consent' => consentEvidence()]);

    expect($id)->not->toBeEmpty()
        ->and(fn () => $admin->assign((string) $affiliate->getKey(), null, 'user', 'cust-1', ['consent' => consentEvidence()]))
        ->toThrow(LogicException::class);
});

test('authoritative customer assignments drive conversions without a cart attribution', function (): void {
    $assigned = assignmentAffiliate('CUST02');
    $admin = app(CustomerAssignmentAdministration::class);
    $assignmentId = $admin->assign((string) $assigned->getKey(), null, 'user', 'cust-2', ['consent' => consentEvidence()]);

    $cart = app('cart')->getCurrentCart();
    $data = app(CartConversionRecording::class)->record($cart, [
        'customer_type' => 'user',
        'customer_id' => 'cust-2',
        'external_reference' => 'CUST-002',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
    ]);

    $conversion = AffiliateConversion::query()->findOrFail($data->id);

    expect($conversion->affiliate_id)->toBe((string) $assigned->getKey())
        ->and($conversion->customer_assignment_id)->toBe($assignmentId);
});

test('fixed-count assignments expire after the configured conversions', function (): void {
    $affiliate = assignmentAffiliate('CUST03');
    $admin = app(CustomerAssignmentAdministration::class);
    $id = $admin->assign((string) $affiliate->getKey(), null, 'user', 'cust-3', [
        'consent' => consentEvidence(),
        'conversion_limit' => 1,
    ]);

    $reader = app(CustomerAssignmentReader::class);

    expect($reader->activeFor('user', 'cust-3', null)?->id)->toBe($id);

    expect($reader->consume($id))->toBeTrue()
        ->and($reader->activeFor('user', 'cust-3', null))->toBeNull();
});

test('duration expiry termination and explicit reassignment are enforced', function (): void {
    $first = assignmentAffiliate('CUST04');
    $second = assignmentAffiliate('CUST05');
    $admin = app(CustomerAssignmentAdministration::class);
    $reader = app(CustomerAssignmentReader::class);

    $expiredId = $admin->assign((string) $first->getKey(), null, 'user', 'cust-4', [
        'consent' => consentEvidence(),
        'expires_at' => CarbonImmutable::now()->subDay(),
    ]);

    expect($reader->activeFor('user', 'cust-4', null))->toBeNull();

    $admin->terminate($expiredId, 'test cleanup');

    $newId = $admin->reassign('user', 'cust-4', null, (string) $second->getKey(), ['consent' => consentEvidence()]);

    expect($reader->activeFor('user', 'cust-4', null)?->affiliateId)->toBe((string) $second->getKey())
        ->and($reader->activeFor('user', 'cust-4', null)?->id)->toBe($newId);

    // Reassignment terminates the prior active assignment explicitly.
    $third = assignmentAffiliate('CUST06');
    $admin->reassign('user', 'cust-4', null, (string) $third->getKey(), ['consent' => consentEvidence()]);

    expect($reader->activeFor('user', 'cust-4', null)?->affiliateId)->toBe((string) $third->getKey());
});

test('duration expiry frees the active assignment slot without erasing historical eligibility', function (): void {
    $first = assignmentAffiliate('CUST-EXP-A');
    $second = assignmentAffiliate('CUST-EXP-B');
    $admin = app(CustomerAssignmentAdministration::class);
    $start = CarbonImmutable::now()->subDays(2);
    $id = $admin->assign((string) $first->getKey(), null, 'user', 'expiry-replacement', [
        'consent' => consentEvidence(),
        'expires_at' => $start->addDay(),
    ]);
    AffiliateCustomerAssignment::query()->whereKey($id)->update(['assigned_at' => $start]);

    $replacement = $admin->assign((string) $second->getKey(), null, 'user', 'expiry-replacement', ['consent' => consentEvidence()]);

    expect(AffiliateCustomerAssignment::query()->findOrFail($id)->status)->toBe('expired')
        ->and(app(CustomerAssignmentReader::class)->activeFor('user', 'expiry-replacement', null)?->id)->toBe($replacement)
        ->and(app(CustomerAssignmentReader::class)->activeFor('user', 'expiry-replacement', null, $start->addHour())?->id)->toBe($id);
});

test('the active assignment index rejects duplicate global owner and program tuples', function (): void {
    config(['affiliates.owner.enabled' => false]);
    $affiliate = assignmentAffiliate('CUST-UNIQUE');
    $attributes = [
        'affiliate_id' => $affiliate->getKey(),
        'program_id' => null,
        'customer_type' => 'user',
        'customer_id' => 'global-duplicate',
        'status' => 'active',
        'assigned_at' => CarbonImmutable::now(),
        'consent' => consentEvidence(),
    ];
    AffiliateCustomerAssignment::create($attributes);

    expect(fn () => (new AffiliateCustomerAssignment)->getConnection()->transaction(fn () => AffiliateCustomerAssignment::create($attributes)))
        ->toThrow(QueryException::class, '23505');
});

test('disabled affiliates cannot claim or consume an existing customer assignment', function (): void {
    $affiliate = assignmentAffiliate('CUST-DISABLED');
    $id = app(CustomerAssignmentAdministration::class)->assign((string) $affiliate->getKey(), null, 'user', 'disabled-customer', [
        'consent' => consentEvidence(),
        'conversion_limit' => 2,
    ]);
    $reader = app(CustomerAssignmentReader::class);

    expect($reader->activeFor('user', 'disabled-customer', null)?->id)->toBe($id);

    $affiliate->forceFill(['status' => Disabled::class])->save();

    expect($reader->activeFor('user', 'disabled-customer', null))->toBeNull()
        ->and($reader->consume($id))->toBeFalse()
        ->and(AffiliateCustomerAssignment::query()->findOrFail($id)->conversions_used)->toBe(0);
});

test('recorded customer posting replays after its final assignment use and rejects changed terms', function (): void {
    $affiliate = assignmentAffiliate('CUST-POSTING');
    $fallback = assignmentAffiliate('CUST-FALLBACK');
    $assignment = app(CustomerAssignmentAdministration::class)->assign((string) $affiliate->getKey(), null, 'user', 'posting-customer', [
        'consent' => consentEvidence(),
        'conversion_limit' => 1,
    ]);
    $payload = [
        'customer_type' => 'user',
        'customer_id' => 'posting-customer',
        'external_reference' => 'CUSTOMER-POSTING-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
    ];
    $recorder = app(CartConversionRecording::class);
    $first = $recorder->recordForOrderPayload($payload);
    expect($first?->affiliateId)->toBe((string) $affiliate->getKey())
        ->and($recorder->recordForOrderPayload($payload)?->id)->toBe($first?->id)
        ->and(AffiliateCustomerAssignment::query()->findOrFail($assignment)->conversions_used)->toBe(1);

    app(CustomerAssignmentAdministration::class)->reassign('user', 'posting-customer', null, (string) $fallback->getKey(), ['consent' => consentEvidence()]);
    expect($recorder->recordForOrderPayload($payload)?->id)->toBe($first?->id)
        ->and(fn () => $recorder->recordForOrderPayload(array_replace($payload, ['total' => 20000])))->toThrow(InvalidArgumentException::class)
        ->and(AffiliateConversion::query()->where('external_reference', 'CUSTOMER-POSTING-1')->count())->toBe(1);

    $second = $recorder->recordForOrderPayload(array_replace($payload, ['external_reference' => 'CUSTOMER-POSTING-2']));
    expect($second?->affiliateId)->toBe((string) $fallback->getKey());
});

test('exact replay never redistributes an accepted commercial posting to disjoint beneficiaries', function (): void {
    $primary = assignmentAffiliate('CUST-DISTRIBUTION-PRIMARY');
    $first = assignmentAffiliate('CUST-DISTRIBUTION-FIRST');
    $second = assignmentAffiliate('CUST-DISTRIBUTION-SECOND');
    $distribution = Mockery::mock(AttributionDistribution::class);
    $distribution->shouldReceive('distribute')->once()->andReturn([$first->id => 1.0]);
    app()->instance(AttributionDistribution::class, $distribution);
    $payload = [
        'affiliate_id' => $primary->id,
        'external_reference' => 'DISJOINT-POSTING',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
    ];
    $recorded = app(CartConversionRecording::class)->recordForOrderPayload($payload);
    expect($recorded?->affiliateId)->toBe($first->id);

    $changed = Mockery::mock(AttributionDistribution::class);
    $changed->shouldReceive('distribute')->once()->andReturn([$second->id => 1.0]);
    app()->instance(AttributionDistribution::class, $changed);
    app()->forgetInstance(CartConversionRecording::class);
    $recorder = app(CartConversionRecording::class);

    expect($recorder->recordForOrderPayload($payload)?->id)->toBe($recorded?->id)
        ->and($recorder->recordForOrderPayload(array_replace($payload, ['external_reference' => 'DISJOINT-NEW']))?->affiliateId)->toBe($second->id)
        ->and(AffiliateConversion::query()->where('external_reference', 'DISJOINT-POSTING')->count())->toBe(1);
});

test('a live customer assignment blocks affiliate deletion until it is terminated', function (): void {
    $affiliate = assignmentAffiliate('CUST-DEL-LIVE');
    $admin = app(CustomerAssignmentAdministration::class);
    $id = $admin->assign((string) $affiliate->getKey(), null, 'user', 'cust-delete-live', ['consent' => consentEvidence()]);

    expect(fn () => app(AffiliateRemoval::class)->delete((string) $affiliate->getKey()))
        ->toThrow(ValidationException::class);
    expect(Affiliate::query()->whereKey($affiliate->getKey())->exists())->toBeTrue()
        ->and(AffiliateCustomerAssignment::query()->findOrFail($id)->status)->toBe('active');

    $admin->terminate($id, 'removal cleanup');

    expect(app(AffiliateRemoval::class)->delete((string) $affiliate->getKey()))->toBeTrue()
        ->and(Affiliate::query()->whereKey($affiliate->getKey())->exists())->toBeFalse()
        ->and(AffiliateCustomerAssignment::query()->findOrFail($id)->status)->toBe('terminated')
        ->and(AffiliateCustomerAssignment::query()->findOrFail($id)->termination_reason)->toBe('removal cleanup');
});

test('expired customer assignment evidence remains after deletion and renewal cannot revive it', function (): void {
    $affiliate = assignmentAffiliate('CUST-DEL-EXPIRED');
    $admin = app(CustomerAssignmentAdministration::class);
    $expiresAt = CarbonImmutable::now()->subDay();
    $id = $admin->assign((string) $affiliate->getKey(), null, 'user', 'cust-delete-expired', [
        'consent' => consentEvidence(),
        'expires_at' => $expiresAt,
    ]);

    expect(app(AffiliateRemoval::class)->delete((string) $affiliate->getKey()))->toBeTrue()
        ->and(Affiliate::query()->whereKey($affiliate->getKey())->exists())->toBeFalse();

    $assignment = AffiliateCustomerAssignment::query()->findOrFail($id);

    expect($assignment->expires_at?->toIso8601String())->toBe($expiresAt->toIso8601String())
        ->and(app(CustomerAssignmentReader::class)->activeFor('user', 'cust-delete-expired', null))->toBeNull();
    expect(fn () => $admin->renew($id, CarbonImmutable::now()->addYear()))
        ->toThrow(LogicException::class);
    expect(AffiliateCustomerAssignment::query()->findOrFail($id)->expires_at?->toIso8601String())->toBe($expiresAt->toIso8601String());
});

test('renewing an expired customer assignment succeeds while its affiliate remains attributable', function (): void {
    $affiliate = assignmentAffiliate('CUST-RENEW-LIVE');
    $admin = app(CustomerAssignmentAdministration::class);
    $id = $admin->assign((string) $affiliate->getKey(), null, 'user', 'cust-renew-live', [
        'consent' => consentEvidence(),
        'expires_at' => CarbonImmutable::now()->subDay(),
    ]);

    expect(app(CustomerAssignmentReader::class)->activeFor('user', 'cust-renew-live', null))->toBeNull();

    $admin->renew($id, CarbonImmutable::now()->addDays(30));

    expect(app(CustomerAssignmentReader::class)->activeFor('user', 'cust-renew-live', null)?->id)->toBe($id);
    expect(fn () => app(AffiliateRemoval::class)->delete((string) $affiliate->getKey()))
        ->toThrow(ValidationException::class);
});

test('customer assignment deletion respects owner scope', function (): void {
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $consent = ['given_at' => CarbonImmutable::now()->subDay()->toIso8601String(), 'source' => 'checkout'];
    $affiliateA = OwnerContext::withOwner($ownerA, fn (): Affiliate => assignmentAffiliate('CUST-OWN-DEL-A'));
    $id = OwnerContext::withOwner($ownerA, fn (): string => app(CustomerAssignmentAdministration::class)->assign(
        (string) $affiliateA->getKey(),
        null,
        'user',
        'cust-owner-delete',
        ['consent' => $consent],
    ));

    expect(fn () => OwnerContext::withOwner($ownerB, fn (): bool => app(AffiliateRemoval::class)->delete((string) $affiliateA->getKey())))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => OwnerContext::withOwner($ownerB, fn (): string => app(CustomerAssignmentAdministration::class)->assign(
        (string) $affiliateA->getKey(),
        null,
        'user',
        'cust-owner-delete-cross',
        ['consent' => $consent],
    )))->toThrow(InvalidArgumentException::class);
    expect(fn () => OwnerContext::withOwner($ownerA, fn (): bool => app(AffiliateRemoval::class)->delete((string) $affiliateA->getKey())))
        ->toThrow(ValidationException::class);
    expect(Affiliate::query()->withoutOwnerScope()->whereKey($affiliateA->getKey())->exists())->toBeTrue()
        ->and(AffiliateCustomerAssignment::query()->withoutOwnerScope()->findOrFail($id)->status)->toBe('active');
});

test('reassignment canonicalises customer and program keys like assignment', function (): void {
    $first = assignmentAffiliate('CUST-TRIM-A');
    $second = assignmentAffiliate('CUST-TRIM-B');
    $admin = app(CustomerAssignmentAdministration::class);
    $id = $admin->assign((string) $first->getKey(), null, 'user', 'cust-trim', ['consent' => consentEvidence()]);

    $newId = $admin->reassign('  user  ', '  cust-trim  ', '   ', (string) $second->getKey(), ['consent' => consentEvidence()]);

    expect($newId)->not->toBe($id)
        ->and(AffiliateCustomerAssignment::query()->findOrFail($id)->status)->toBe('terminated')
        ->and(app(CustomerAssignmentReader::class)->activeFor('user', 'cust-trim', null)?->id)->toBe($newId)
        ->and(app(CustomerAssignmentReader::class)->activeFor('user', 'cust-trim', null)?->affiliateId)->toBe((string) $second->getKey());
});

test('reassignment terminates only the exact owner tuple assignment', function (): void {
    $first = assignmentAffiliate('CUST-TUPLE-A');
    $second = assignmentAffiliate('CUST-TUPLE-B');
    $admin = app(CustomerAssignmentAdministration::class);
    $id = $admin->assign((string) $first->getKey(), null, 'user', 'cust-reassign-tuple', ['consent' => consentEvidence()]);

    $forged = new AffiliateCustomerAssignment;
    $forged->forceFill([
        'affiliate_id' => (string) $first->getKey(),
        'owner_type' => 'other-owner-type',
        'owner_id' => (string) $first->getKey(),
        'program_id' => null,
        'customer_type' => 'user',
        'customer_id' => 'cust-reassign-tuple',
        'status' => 'active',
        'assigned_at' => CarbonImmutable::now()->subMinute(),
        'consent' => consentEvidence(),
    ])->save();

    $newId = $admin->reassign('user', 'cust-reassign-tuple', null, (string) $second->getKey(), ['consent' => consentEvidence()]);

    expect(AffiliateCustomerAssignment::query()->findOrFail($id)->status)->toBe('terminated')
        ->and(AffiliateCustomerAssignment::query()->findOrFail($forged->getKey())->status)->toBe('active')
        ->and(AffiliateCustomerAssignment::query()->findOrFail($newId)->affiliate_id)->toBe((string) $second->getKey());
});

test('renewal cannot revive an assignment terminated by reassignment', function (): void {
    $first = assignmentAffiliate('CUST-REASSIGN-RENEW-A');
    $second = assignmentAffiliate('CUST-REASSIGN-RENEW-B');
    $admin = app(CustomerAssignmentAdministration::class);
    $id = $admin->assign((string) $first->getKey(), null, 'user', 'cust-reassign-renew', ['consent' => consentEvidence()]);
    $newId = $admin->reassign('user', 'cust-reassign-renew', null, (string) $second->getKey(), ['consent' => consentEvidence()]);

    expect(fn () => $admin->renew($id, CarbonImmutable::now()->addDays(30)))
        ->toThrow(LogicException::class);

    $admin->renew($newId, CarbonImmutable::now()->addDays(30));

    expect(AffiliateCustomerAssignment::query()->findOrFail($newId)->status)->toBe('active')
        ->and(app(CustomerAssignmentReader::class)->activeFor('user', 'cust-reassign-renew', null)?->id)->toBe($newId);
});

test('live customer assignment predicate matches the deletion guard', function (): void {
    $liveAffiliate = assignmentAffiliate('CUST-PRED-LIVE');
    $expiredAffiliate = assignmentAffiliate('CUST-PRED-EXPIRED');
    $emptyAffiliate = assignmentAffiliate('CUST-PRED-EMPTY');
    $admin = app(CustomerAssignmentAdministration::class);
    $admin->assign((string) $liveAffiliate->getKey(), null, 'user', 'cust-pred-live', ['consent' => consentEvidence()]);
    $admin->assign((string) $expiredAffiliate->getKey(), null, 'user', 'cust-pred-expired', [
        'consent' => consentEvidence(),
        'expires_at' => CarbonImmutable::now()->subDay(),
    ]);

    $guard = app(CustomerAssignmentRemovalGuard::class);
    $identity = spl_object_id((new AffiliateCustomerAssignment)->getConnection());

    Affiliate::query()->lockForUpdate()->findOrFail($liveAffiliate->getKey());
    Affiliate::query()->lockForUpdate()->findOrFail($expiredAffiliate->getKey());
    Affiliate::query()->lockForUpdate()->findOrFail($emptyAffiliate->getKey());

    expect($guard->hasLiveAssignments((string) $liveAffiliate->getKey(), $identity))->toBeTrue()
        ->and($guard->hasLiveAssignments((string) $expiredAffiliate->getKey(), $identity))->toBeFalse()
        ->and($guard->hasLiveAssignments((string) $emptyAffiliate->getKey(), $identity))->toBeFalse();
    expect(fn () => $guard->hasLiveAssignments((string) $liveAffiliate->getKey(), -1))->toThrow(LogicException::class);
    expect(fn () => $guard->assertCanRemove((string) $liveAffiliate->getKey(), -1))->toThrow(LogicException::class);
    expect(fn () => $guard->assertCanRemove((string) $liveAffiliate->getKey(), $identity))->toThrow(ValidationException::class);
    expect(fn () => $guard->hasLiveAssignments((string) Str::uuid(), $identity))->toThrow(LogicException::class);
});

test('canceled customer assignment mutations fail closed', function (): void {
    $first = assignmentAffiliate('CUST-CANCEL-A');
    $second = assignmentAffiliate('CUST-CANCEL-B');
    $admin = app(CustomerAssignmentAdministration::class);
    $id = $admin->assign((string) $first->getKey(), null, 'user', 'cust-cancel-mutation', ['consent' => consentEvidence()]);

    AffiliateCustomerAssignment::saving(static fn (): bool => false);

    expect(fn () => $admin->terminate($id, 'vetoed'))->toThrow(LogicException::class);
    expect(fn () => $admin->renew($id, CarbonImmutable::now()->addDays(30)))->toThrow(LogicException::class);
    expect(fn () => $admin->reassign('user', 'cust-cancel-mutation', null, (string) $second->getKey(), ['consent' => consentEvidence()]))->toThrow(LogicException::class);

    $assignment = AffiliateCustomerAssignment::query()->findOrFail($id);

    expect($assignment->status)->toBe('active')
        ->and($assignment->terminated_at)->toBeNull()
        ->and($assignment->expires_at)->toBeNull()
        ->and(AffiliateCustomerAssignment::query()->where('customer_id', 'cust-cancel-mutation')->count())->toBe(1);
});

test('usable-at query scope matches isUsableAt at every boundary', function (): void {
    $at = CarbonImmutable::parse('2026-06-15T12:00:00Z');
    $cases = [
        ['code' => 'CUST-PARITY-01', 'status' => 'active', 'assigned_at' => $at->subDays(2), 'expires_at' => null, 'terminated_at' => null, 'conversion_limit' => null, 'conversions_used' => 0],
        ['code' => 'CUST-PARITY-02', 'status' => 'active', 'assigned_at' => $at->subDays(2), 'expires_at' => $at->addDay(), 'terminated_at' => null, 'conversion_limit' => null, 'conversions_used' => 0],
        ['code' => 'CUST-PARITY-03', 'status' => 'active', 'assigned_at' => $at->subDays(3), 'expires_at' => $at->subDay(), 'terminated_at' => null, 'conversion_limit' => null, 'conversions_used' => 0],
        ['code' => 'CUST-PARITY-04', 'status' => 'active', 'assigned_at' => $at->subDays(2), 'expires_at' => $at, 'terminated_at' => null, 'conversion_limit' => null, 'conversions_used' => 0],
        ['code' => 'CUST-PARITY-05', 'status' => 'terminated', 'assigned_at' => $at->subDays(3), 'expires_at' => $at->addDay(), 'terminated_at' => $at->subHour(), 'conversion_limit' => null, 'conversions_used' => 0],
        ['code' => 'CUST-PARITY-06', 'status' => 'terminated', 'assigned_at' => $at->subDays(2), 'expires_at' => $at->addDays(2), 'terminated_at' => $at->addDay(), 'conversion_limit' => null, 'conversions_used' => 0],
        ['code' => 'CUST-PARITY-07', 'status' => 'expired', 'assigned_at' => $at->subDays(2), 'expires_at' => $at->addDay(), 'terminated_at' => null, 'conversion_limit' => null, 'conversions_used' => 0],
        ['code' => 'CUST-PARITY-08', 'status' => 'expired', 'assigned_at' => $at->subDays(3), 'expires_at' => $at->subDay(), 'terminated_at' => null, 'conversion_limit' => null, 'conversions_used' => 0],
        ['code' => 'CUST-PARITY-09', 'status' => 'expired', 'assigned_at' => $at->subDays(2), 'expires_at' => null, 'terminated_at' => null, 'conversion_limit' => null, 'conversions_used' => 0],
        ['code' => 'CUST-PARITY-10', 'status' => 'pending', 'assigned_at' => $at->subDays(2), 'expires_at' => null, 'terminated_at' => null, 'conversion_limit' => null, 'conversions_used' => 0],
        ['code' => 'CUST-PARITY-11', 'status' => 'active', 'assigned_at' => $at->subDays(2), 'expires_at' => null, 'terminated_at' => null, 'conversion_limit' => 2, 'conversions_used' => 2],
        ['code' => 'CUST-PARITY-12', 'status' => 'active', 'assigned_at' => $at->subDays(2), 'expires_at' => null, 'terminated_at' => null, 'conversion_limit' => 2, 'conversions_used' => 1],
        ['code' => 'CUST-PARITY-13', 'status' => 'active', 'assigned_at' => $at->subDays(2), 'expires_at' => null, 'terminated_at' => null, 'conversion_limit' => null, 'conversions_used' => 99],
        ['code' => 'CUST-PARITY-14', 'status' => 'active', 'assigned_at' => $at->addDay(), 'expires_at' => null, 'terminated_at' => null, 'conversion_limit' => null, 'conversions_used' => 0],
        ['code' => 'CUST-PARITY-15', 'status' => 'active', 'assigned_at' => $at->subDays(3), 'expires_at' => null, 'terminated_at' => $at->subDay(), 'conversion_limit' => null, 'conversions_used' => 0],
        ['code' => 'CUST-PARITY-16', 'status' => 'active', 'assigned_at' => $at->subDays(2), 'expires_at' => null, 'terminated_at' => $at, 'conversion_limit' => null, 'conversions_used' => 0],
    ];

    foreach ($cases as $case) {
        $affiliate = assignmentAffiliate($case['code']);
        $assignment = new AffiliateCustomerAssignment;
        $assignment->forceFill([
            'affiliate_id' => (string) $affiliate->getKey(),
            'program_id' => null,
            'customer_type' => 'user',
            'customer_id' => 'cust-parity-' . $case['code'],
            'status' => $case['status'],
            'assigned_at' => $case['assigned_at'],
            'expires_at' => $case['expires_at'],
            'conversion_limit' => $case['conversion_limit'],
            'conversions_used' => $case['conversions_used'],
            'terminated_at' => $case['terminated_at'],
            'termination_reason' => $case['status'] === 'terminated' ? 'parity' : null,
            'consent' => consentEvidence(),
        ])->save();
    }

    $fractionalCases = [
        ['code' => 'CUST-PARITY-17', 'status' => 'active', 'assigned_at' => $at->subDays(2), 'expires_at' => $at->addMilliseconds(500), 'terminated_at' => null, 'column' => 'expires_at', 'stored' => '2026-06-15 12:00:00.500000+00:00'],
        ['code' => 'CUST-PARITY-18', 'status' => 'terminated', 'assigned_at' => $at->subDays(2), 'expires_at' => $at->addDays(2), 'terminated_at' => $at->addMilliseconds(250), 'column' => 'terminated_at', 'stored' => '2026-06-15 12:00:00.250000+00:00'],
        ['code' => 'CUST-PARITY-19', 'status' => 'expired', 'assigned_at' => $at->subDays(2), 'expires_at' => $at->subMilliseconds(500), 'terminated_at' => null, 'column' => 'expires_at', 'stored' => '2026-06-15 11:59:59.500000+00:00'],
        ['code' => 'CUST-PARITY-20', 'status' => 'active', 'assigned_at' => $at->addMilliseconds(500), 'expires_at' => null, 'terminated_at' => null, 'column' => 'assigned_at', 'stored' => '2026-06-15 12:00:00.500000+00:00'],
    ];

    foreach ($fractionalCases as $case) {
        $affiliate = assignmentAffiliate($case['code']);
        $assignment = new AffiliateCustomerAssignment;
        $assignment->forceFill([
            'affiliate_id' => (string) $affiliate->getKey(),
            'program_id' => null,
            'customer_type' => 'user',
            'customer_id' => 'cust-parity-' . $case['code'],
            'status' => $case['status'],
            'assigned_at' => $case['assigned_at'],
            'expires_at' => $case['expires_at'],
            'conversion_limit' => null,
            'conversions_used' => 0,
            'terminated_at' => $case['terminated_at'],
            'termination_reason' => $case['status'] === 'terminated' ? 'parity' : null,
            'consent' => consentEvidence(),
        ])->save();

        AffiliateCustomerAssignment::query()->whereKey($assignment->getKey())->update([$case['column'] => $case['stored']]);
    }

    $models = AffiliateCustomerAssignment::query()->withoutOwnerScope()->get();

    foreach ([$at->subDays(3), $at->subDays(2), $at->subDay(), $at->subHours(2), $at->subHour(), $at, $at->addDay(), $at->addDays(2), $at->subMilliseconds(501), $at->subMilliseconds(500), $at->addMilliseconds(250), $at->addMilliseconds(499), $at->addMilliseconds(500), $at->addMilliseconds(501), $at->setTimezone('Asia/Kuala_Lumpur'), $at->addMilliseconds(500)->setTimezone('America/New_York'), $at->subDay()->setTimezone('Pacific/Kiritimati'), $at->addDay()->setTimezone('Pacific/Kiritimati')] as $when) {
        $expected = $models->filter(fn (AffiliateCustomerAssignment $model): bool => $model->isUsableAt($when))
            ->map(fn (AffiliateCustomerAssignment $model): string => (string) $model->getKey())
            ->sort()->values()->all();
        $actual = AffiliateCustomerAssignment::query()->withoutOwnerScope()->usableAt($when)->get()
            ->map(fn (AffiliateCustomerAssignment $model): string => (string) $model->getKey())
            ->sort()->values()->all();

        expect($actual)->toBe($expected);
    }
});

test('live assignment exclusion filters affiliate selection before limit', function (): void {
    $liveAffiliate = assignmentAffiliate('CUST-EXCL-01-LIVE');
    $expiredAffiliate = assignmentAffiliate('CUST-EXCL-02-EXPIRED');
    $terminatedAffiliate = assignmentAffiliate('CUST-EXCL-03-TERMINATED');
    $emptyAffiliate = assignmentAffiliate('CUST-EXCL-04-EMPTY');
    $foreignAffiliate = assignmentAffiliate('CUST-EXCL-05-FOREIGN');
    $admin = app(CustomerAssignmentAdministration::class);
    $admin->assign((string) $liveAffiliate->getKey(), null, 'user', 'cust-excl-live', ['consent' => consentEvidence()]);
    $admin->assign((string) $expiredAffiliate->getKey(), null, 'user', 'cust-excl-expired', [
        'consent' => consentEvidence(),
        'expires_at' => CarbonImmutable::now()->subDay(),
    ]);
    $terminatedId = $admin->assign((string) $terminatedAffiliate->getKey(), null, 'user', 'cust-excl-terminated', ['consent' => consentEvidence()]);
    $admin->terminate($terminatedId, 'parity cleanup');
    $admin->assign((string) $foreignAffiliate->getKey(), null, 'user', 'cust-excl-foreign-own', [
        'consent' => consentEvidence(),
        'expires_at' => CarbonImmutable::now()->subDay(),
    ]);
    $foreign = new AffiliateCustomerAssignment;
    $foreign->forceFill([
        'affiliate_id' => (string) $foreignAffiliate->getKey(),
        'owner_type' => 'other-owner-type',
        'owner_id' => (string) $foreignAffiliate->getKey(),
        'program_id' => null,
        'customer_type' => 'user',
        'customer_id' => 'cust-excl-foreign-other',
        'status' => 'active',
        'assigned_at' => CarbonImmutable::now()->subMinute(),
        'consent' => consentEvidence(),
    ])->save();

    $guard = app(CustomerAssignmentRemovalGuard::class);
    $identity = spl_object_id((new AffiliateCustomerAssignment)->getConnection());

    $codes = $guard->excludeAffiliatesWithLiveAssignments(Affiliate::query()->orderBy('code'), $identity)->pluck('code')->all();

    expect($codes)->toBe(['CUST-EXCL-02-EXPIRED', 'CUST-EXCL-03-TERMINATED', 'CUST-EXCL-04-EMPTY']);
    expect($guard->excludeAffiliatesWithLiveAssignments(Affiliate::query()->orderBy('code')->limit(1), $identity)->first()?->code)->toBe('CUST-EXCL-02-EXPIRED');
    expect(fn () => $guard->excludeAffiliatesWithLiveAssignments(Affiliate::query(), -1))->toThrow(LogicException::class);
    expect(fn () => $guard->excludeAffiliatesWithLiveAssignments(AffiliateCustomerAssignment::query(), $identity))->toThrow(InvalidArgumentException::class);
});

test('program-scoped renewal succeeds with an active membership', function (): void {
    $affiliate = assignmentAffiliate('CUST-RENEW-PROG');
    $program = assignmentRenewalProgram('renew-prog');
    assignmentRenewalMembership($affiliate, $program);
    $admin = app(CustomerAssignmentAdministration::class);
    $id = $admin->assign((string) $affiliate->getKey(), (string) $program->getKey(), 'user', 'cust-renew-prog', [
        'consent' => consentEvidence(),
        'expires_at' => CarbonImmutable::now()->subDay(),
    ]);

    $admin->renew($id, CarbonImmutable::now()->addDays(30));

    expect(app(CustomerAssignmentReader::class)->activeFor('user', 'cust-renew-prog', (string) $program->getKey())?->id)->toBe($id);
    expect(fn () => app(AffiliateRemoval::class)->delete((string) $affiliate->getKey()))
        ->toThrow(ValidationException::class);
});

test('program-scoped renewal rejects a revoked membership and keeps the original expiry', function (): void {
    $affiliate = assignmentAffiliate('CUST-RENEW-REVOKED');
    $program = assignmentRenewalProgram('renew-revoked');
    $membership = assignmentRenewalMembership($affiliate, $program);
    $admin = app(CustomerAssignmentAdministration::class);
    $expiresAt = CarbonImmutable::now()->subDay();
    $id = $admin->assign((string) $affiliate->getKey(), (string) $program->getKey(), 'user', 'cust-renew-revoked', [
        'consent' => consentEvidence(),
        'expires_at' => $expiresAt,
    ]);

    $membership->forceFill(['suspended_at' => CarbonImmutable::now()])->save();

    expect(fn () => $admin->renew($id, CarbonImmutable::now()->addDays(30)))
        ->toThrow(InvalidArgumentException::class);
    expect(AffiliateCustomerAssignment::query()->findOrFail($id)->expires_at?->toIso8601String())->toBe($expiresAt->toIso8601String())
        ->and(app(CustomerAssignmentReader::class)->activeFor('user', 'cust-renew-revoked', (string) $program->getKey()))->toBeNull();
});

test('program-scoped renewal rejects a removed program and keeps the original expiry', function (): void {
    $affiliate = assignmentAffiliate('CUST-RENEW-REMOVED');
    $program = assignmentRenewalProgram('renew-removed');
    assignmentRenewalMembership($affiliate, $program);
    $admin = app(CustomerAssignmentAdministration::class);
    $expiresAt = CarbonImmutable::now()->subDay();
    $id = $admin->assign((string) $affiliate->getKey(), (string) $program->getKey(), 'user', 'cust-renew-removed', [
        'consent' => consentEvidence(),
        'expires_at' => $expiresAt,
    ]);

    AffiliateProgram::query()->whereKey($program->getKey())->delete();

    expect(fn () => $admin->renew($id, CarbonImmutable::now()->addDays(30)))
        ->toThrow(InvalidArgumentException::class);
    expect(AffiliateCustomerAssignment::query()->findOrFail($id)->expires_at?->toIso8601String())->toBe($expiresAt->toIso8601String())
        ->and(app(CustomerAssignmentReader::class)->activeFor('user', 'cust-renew-removed', (string) $program->getKey()))->toBeNull();
});
