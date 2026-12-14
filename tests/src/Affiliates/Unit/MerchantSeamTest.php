<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\FraudRule;
use AIArmada\Affiliates\Contracts\MerchantIdentity;
use AIArmada\Affiliates\Contracts\MerchantLedger;
use AIArmada\Affiliates\Data\ClickFraudEvidence;
use AIArmada\Affiliates\Data\ConversionFraudEvidence;
use AIArmada\Affiliates\Data\ExternalConversion;
use AIArmada\Affiliates\Data\FraudFinding;
use AIArmada\Affiliates\Data\PostedConversion;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Events\AffiliateConversionRecorded;
use AIArmada\Affiliates\Features\Attribution\Api\PromotionCodeAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedPromotionRedemption;
use AIArmada\Affiliates\Features\Conversions\Actions\ApplyConversionAccounting;
use AIArmada\Affiliates\Features\Conversions\Actions\ExternalConversionLedger;
use AIArmada\Affiliates\Features\Conversions\Actions\VoidAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionInspectionReader;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Fraud\Actions\AnalyzeFraud;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSeverity;
use AIArmada\Affiliates\Features\Fraud\Queries\FraudEvidenceQuery;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateReferenceReader;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Contacting\Data\ContactMethodData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

function merchantSeamProgram(array $attributes = []): AffiliateProgram
{
    return AffiliateProgram::create(array_merge([
        'name' => 'Seam Program',
        'slug' => 'seam-program-' . uniqid(),
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'requires_approval' => false,
        'commission_type' => CommissionType::Percentage,
    ], $attributes));
}

function merchantSeamDraft(string $affiliateId, array $overrides = []): ExternalConversion
{
    return new ExternalConversion(...array_merge([
        'source' => 'marketplace',
        'sourceScope' => (string) Str::uuid(),
        'sourceRef' => (string) Str::uuid(),
        'affiliateId' => $affiliateId,
        'revenueMinor' => 89900,
        'currency' => 'MYR',
        'externalReference' => 'ORDER-SEAM-' . uniqid(),
        'commissionMinor' => 13485,
        'occurredAt' => CarbonImmutable::now()->subDay()->startOfSecond(),
    ], $overrides));
}

function merchantSeamVerifiedAffiliate(string $email): Affiliate
{
    $affiliate = createTestAffiliate(['handle' => 'seam-' . Str::lower(Str::random(12))]);
    $affiliate->addContactMethod(new ContactMethodData(
        type: 'email',
        purpose: 'general',
        value: $email,
        isPrimary: true,
        isVerified: true,
        verifiedAt: CarbonImmutable::now(),
    ));

    return $affiliate;
}

describe('merchant seam', function (): void {
    test('ledger posts an external conversion idempotently', function (): void {
        $affiliate = createTestAffiliate();
        $draft = merchantSeamDraft((string) $affiliate->getKey());
        $ledger = app(MerchantLedger::class);

        $first = $ledger->postExternalConversion($draft);
        $second = $ledger->postExternalConversion($draft);

        expect($first)->not->toBeNull()
            ->and($second)->not->toBeNull()
            ->and($first->id)->toBe($second->id)
            ->and($first->affiliateCode)->toBe($affiliate->code)
            ->and(AffiliateConversion::query()->where('origin', 'marketplace')->count())->toBe(1);

        expect($ledger->findPosted('marketplace', $draft->sourceRef)?->id)->toBe($first->id)
            ->and($ledger->findPosted('marketplace', 'missing'))->toBeNull()
            ->and($ledger->postingsForSourceRef('marketplace', $draft->sourceRef))->toHaveCount(1);
    });

    test('standalone promotion passes bind a verified event to one canonical posting and immutable transaction terms', function (): void {
        $affiliate = createTestAffiliate();
        $program = merchantSeamProgram(['currency' => 'MYR']);
        AffiliateProgramMembership::create([
            'affiliate_id' => $affiliate->id,
            'program_id' => $program->id,
            'status' => MembershipStatus::Approved,
            'applied_at' => now()->subMinutes(2),
            'approved_at' => now()->subMinute(),
        ]);

        $codes = app(PromotionCodeAdministration::class);
        $pass = $codes->issuePass($affiliate->id, $program->id, 'standalone-merchant', CarbonImmutable::now()->addHour());
        $at = CarbonImmutable::now()->startOfSecond();
        $draft = merchantSeamDraft($affiliate->id, [
            'source' => 'physical-store',
            'sourceScope' => 'standalone-merchant',
            'externalReference' => 'paid-invoice',
            'programId' => $program->id,
            'affiliatePromotionCodeId' => $pass->id,
            'occurredAt' => $at,
        ]);
        $ledger = app(MerchantLedger::class);

        expect($codes->resolvePass($program->id, 'standalone-merchant', $pass->token, $at)?->id)->toBe($pass->id)
            ->and(AffiliateConversion::query()->count())->toBe(0)
            ->and(fn () => $ledger->postExternalConversion($draft))->toThrow(InvalidArgumentException::class);

        $evidence = new VerifiedPromotionRedemption(
            provider: 'fixture-pos',
            providerRedemptionId: 'redemption-standalone',
            evidenceReference: 'proof-standalone',
            promotionCodeId: $pass->id,
            scopeReference: $draft->sourceScope,
            programId: $program->id,
            affiliateId: $affiliate->id,
            externalReference: $draft->externalReference,
            eventType: $draft->eventType,
            revenueMinor: $draft->revenueMinor,
            currency: $draft->currency,
            occurredAt: $at,
            redeemedAt: $at,
        );
        $connection = $affiliate->getConnection();
        $connection->transaction(fn () => $codes->claimVerifiedRedemption($evidence, spl_object_id($connection)));

        $changed = merchantSeamDraft($affiliate->id, [
            'source' => $draft->source,
            'sourceScope' => $draft->sourceScope,
            'sourceRef' => $draft->sourceRef,
            'externalReference' => $draft->externalReference,
            'programId' => $program->id,
            'affiliatePromotionCodeId' => $pass->id,
            'occurredAt' => $at,
            'revenueMinor' => $draft->revenueMinor + 1,
        ]);

        expect(fn () => $ledger->postExternalConversion($changed))->toThrow(InvalidArgumentException::class);

        $posting = $ledger->postExternalConversion($draft);
        $differentOrigin = merchantSeamDraft($affiliate->id, [
            'source' => 'another-ingress',
            'sourceScope' => $draft->sourceScope,
            'sourceRef' => $draft->sourceRef,
            'externalReference' => $draft->externalReference,
            'programId' => $program->id,
            'affiliatePromotionCodeId' => $pass->id,
            'occurredAt' => $at,
        ]);

        expect($posting)->not->toBeNull()
            ->and($ledger->postExternalConversion($draft)?->id)->toBe($posting->id)
            ->and(fn () => $ledger->postExternalConversion($differentOrigin))->toThrow(InvalidArgumentException::class)
            ->and($codes->resolvePass($program->id, 'standalone-merchant', $pass->token, $at))->toBeNull()
            ->and(AffiliateConversion::query()->count())->toBe(1);
    });

    test('ledger rejects a changed tracking reference for the same merchant event', function (): void {
        $affiliate = createTestAffiliate();
        $ledger = app(MerchantLedger::class);
        $first = merchantSeamDraft((string) $affiliate->getKey(), [
            'source' => 'marketplace', 'sourceScope' => 'site-a', 'sourceRef' => 'link-a', 'externalReference' => 'order-a',
        ]);
        $collision = merchantSeamDraft((string) $affiliate->getKey(), [
            'source' => 'marketplace', 'sourceScope' => 'site-a', 'sourceRef' => 'link-b', 'externalReference' => 'order-a',
            'occurredAt' => $first->occurredAt,
        ]);

        expect($ledger->postExternalConversion($first))->not->toBeNull();
        expect(fn () => $ledger->postExternalConversion($collision))->toThrow(InvalidArgumentException::class);
        expect(AffiliateConversion::query()->count())->toBe(1);
    });

    test('ledger isolates identical references and event types by merchant scope', function (): void {
        $affiliate = createTestAffiliate();
        $ledger = app(MerchantLedger::class);
        $first = merchantSeamDraft((string) $affiliate->getKey(), [
            'sourceScope' => 'site-a', 'sourceRef' => 'link-a', 'externalReference' => 'shared-order',
        ]);
        $second = merchantSeamDraft((string) $affiliate->getKey(), [
            'sourceScope' => 'site-b', 'sourceRef' => 'link-b', 'externalReference' => 'shared-order',
            'occurredAt' => $first->occurredAt,
        ]);

        $firstPosting = $ledger->postExternalConversion($first);
        $secondPosting = $ledger->postExternalConversion($second);

        expect($firstPosting)->not->toBeNull()
            ->and($secondPosting)->not->toBeNull()
            ->and($firstPosting->id)->not->toBe($secondPosting->id)
            ->and($ledger->findPosting('marketplace', 'site-a', 'shared-order')?->id)->toBe($firstPosting->id)
            ->and($ledger->findPosting('marketplace', 'site-b', 'shared-order')?->id)->toBe($secondPosting->id)
            ->and(AffiliateConversion::query()->where('source_scope', 'site-a')->count())->toBe(1)
            ->and(AffiliateConversion::query()->where('source_scope', 'site-b')->count())->toBe(1);
    });

    test('ledger rolls back the conversion when accounting fails', function (): void {
        $affiliate = createTestAffiliate();
        $draft = merchantSeamDraft((string) $affiliate->getKey());
        $modelEvent = 'eloquent.creating: ' . AffiliateBalance::class;
        Event::listen($modelEvent, static function (): void {
            throw new RuntimeException('accounting failed');
        });

        try {
            expect(fn () => app(MerchantLedger::class)->postExternalConversion($draft))
                ->toThrow(RuntimeException::class);
        } finally {
            Event::forget($modelEvent);
        }

        expect(AffiliateConversion::query()->where('external_reference', $draft->externalReference)->exists())
            ->toBeFalse();
    });

    test('ledger does not dispatch a recorded event for a fraud-rejected conversion', function (): void {
        $affiliate = createTestAffiliate();
        $draft = merchantSeamDraft((string) $affiliate->getKey());
        Event::fake([AffiliateConversionRecorded::class]);
        $fraud = new AnalyzeFraud(app(FraudEvidenceQuery::class), app(ConversionInspectionReader::class), [new class implements FraudRule
        {
            public function ruleCode(): string
            {
                return 'TEST_BLOCK';
            }

            public function analyzeClick(ClickFraudEvidence $evidence): ?FraudFinding
            {
                return null;
            }

            public function analyzeConversion(ConversionFraudEvidence $evidence): FraudFinding
            {
                return new FraudFinding($this->ruleCode(), 100, FraudSeverity::Critical, 'Test fraud rejection', []);
            }
        }]);
        $ledger = new ExternalConversionLedger(
            app(ApplyConversionAccounting::class),
            $fraud,
            Event::getFacadeRoot(),
            app(VoidAffiliateConversion::class),
        );

        $posted = $ledger->postExternalConversion($draft);
        $conversion = AffiliateConversion::query()->where('external_reference', $draft->externalReference)->firstOrFail();

        expect($posted)->not->toBeNull()
            ->and($conversion->status->equals(RejectedConversion::class))->toBeTrue();

        Event::assertNotDispatched(AffiliateConversionRecorded::class);
    });

    test('ledger requires the canonical affiliate identifier and does not infer an email mapping', function (): void {
        $affiliate = merchantSeamVerifiedAffiliate('seam-linked-' . uniqid() . '@example.com');
        $ledger = app(MerchantLedger::class);

        expect($ledger->postExternalConversion(merchantSeamDraft((string) Str::uuid())))->toBeNull()
            ->and($ledger->postExternalConversion(merchantSeamDraft('not-a-uuid')))->toBeNull()
            ->and($ledger->postExternalConversion(merchantSeamDraft((string) $affiliate->getKey()))?->affiliateCode)->toBe($affiliate->code);
    });

    test('external posting preserves occurrence time and rejects conflicting amounts', function (): void {
        $affiliate = createTestAffiliate();
        $draft = merchantSeamDraft((string) $affiliate->getKey());
        $ledger = app(MerchantLedger::class);
        $ledger->postExternalConversion($draft);

        expect(AffiliateConversion::query()->sole()->occurred_at->equalTo($draft->occurredAt))->toBeTrue();

        $conflict = new ExternalConversion(
            source: $draft->source,
            sourceScope: $draft->sourceScope,
            sourceRef: $draft->sourceRef,
            affiliateId: $draft->affiliateId,
            revenueMinor: $draft->revenueMinor,
            currency: $draft->currency,
            externalReference: $draft->externalReference,
            commissionMinor: $draft->commissionMinor + 1,
            occurredAt: $draft->occurredAt,
        );

        expect(fn () => $ledger->postExternalConversion($conflict))->toThrow(InvalidArgumentException::class);
    });

    test('ledger posts nothing for unresolvable affiliates', function (): void {
        $draft = merchantSeamDraft((string) Str::uuid());

        expect(app(MerchantLedger::class)->postExternalConversion($draft))->toBeNull()
            ->and(AffiliateConversion::query()->exists())->toBeFalse();
    });

    test('identity resolves affiliates by id and email', function (): void {
        $email = 'seam-id-' . uniqid() . '@example.com';
        $affiliate = merchantSeamVerifiedAffiliate($email);
        $identities = app(MerchantIdentity::class);

        expect($identities->find((string) $affiliate->getKey())?->code)->toBe($affiliate->code)
            ->and($identities->find((string) Str::uuid()))->toBeNull()
            ->and($identities->findIdForEmail($email))->toBe((string) $affiliate->getKey())
            ->and($identities->findIdForEmail('nobody-' . uniqid() . '@example.com'))->toBeNull();
    });

    test('merchant recognition resolves owned contact data without ambient owner under automatic eager loading', function (): void {
        config()->set('affiliates.owner.enabled', true);
        config()->set('affiliates.owner.include_global', false);

        $email = 'recognition-' . uniqid() . '@example.com';
        $owner = User::query()->create([
            'name' => 'Recognition Owner',
            'email' => 'owner-' . $email,
            'password' => 'secret',
        ]);
        $affiliate = OwnerContext::withOwner($owner, fn (): Affiliate => merchantSeamVerifiedAffiliate($email));
        $automatic = \Illuminate\Database\Eloquent\Model::isAutomaticallyEagerLoadingRelationships();
        \Illuminate\Database\Eloquent\Model::automaticallyEagerLoadRelationships();

        try {
            $identity = app(MerchantIdentity::class)->find($affiliate->id);
            expect($identity?->id)->toBe($affiliate->id)
                ->and($identity?->email)->toBe($email)
                ->and((string) $identity?->ownerId)->toBe((string) $owner->getKey());
        } finally {
            \Illuminate\Database\Eloquent\Model::automaticallyEagerLoadRelationships($automatic);
        }
    });

    test('identity ignores unverified email and prefers the current owner', function (): void {
        config()->set('affiliates.owner.enabled', true);
        config()->set('affiliates.owner.include_global', false);

        $email = 'shared-' . uniqid() . '@example.com';
        $ownerA = User::query()->create([
            'name' => 'Identity Owner A',
            'email' => 'identity-owner-a-' . uniqid() . '@example.com',
            'password' => 'secret',
        ]);
        $ownerB = User::query()->create([
            'name' => 'Identity Owner B',
            'email' => 'identity-owner-b-' . uniqid() . '@example.com',
            'password' => 'secret',
        ]);
        $affiliateA = OwnerContext::withOwner($ownerA, fn (): Affiliate => merchantSeamVerifiedAffiliate($email));
        $affiliateB = OwnerContext::withOwner($ownerB, fn (): Affiliate => merchantSeamVerifiedAffiliate($email));
        $unverified = OwnerContext::withOwner($ownerB, fn (): Affiliate => createTestAffiliate([
            'handle' => 'seam-unverified-' . Str::lower(Str::random(12)),
            'contact_email' => $email,
        ]));
        $unverifiedMethod = OwnerContext::withOwner($ownerB, fn () => $unverified->contactMethods()
            ->where('value', $email)
            ->firstOrFail());
        $identities = app(MerchantIdentity::class);

        expect(OwnerContext::withOwner($ownerA, fn (): ?string => $identities->findIdForEmail($email)))
            ->toBe((string) $affiliateA->getKey())
            ->and(OwnerContext::withOwner($ownerB, fn (): ?string => $identities->findIdForEmail($email)))
            ->toBe((string) $affiliateB->getKey())
            ->and(OwnerContext::withOwner($ownerA, fn () => $identities->findAccessible((string) $affiliateA->getKey()))?->id)
            ->toBe((string) $affiliateA->getKey())
            ->and(OwnerContext::withOwner($ownerA, fn () => $identities->findAccessible((string) $affiliateB->getKey())))
            ->toBeNull()
            ->and(OwnerContext::withOwner($ownerA, fn () => $identities->findAccessible((string) Str::uuid())))
            ->toBeNull()
            ->and($unverifiedMethod->is_verified)
            ->toBeFalse();
    });

    test('owner references enforce scope, connection and valid identity keys', function (): void {
        config()->set('affiliates.owner.enabled', true);
        config()->set('affiliates.owner.include_global', true);

        $owner = User::query()->create([
            'name' => 'Reference owner',
            'email' => 'reference-owner-' . uniqid() . '@example.com',
            'password' => 'secret',
        ]);
        $other = User::query()->create([
            'name' => 'Other reference owner',
            'email' => 'other-reference-owner-' . uniqid() . '@example.com',
            'password' => 'secret',
        ]);
        $owned = OwnerContext::withOwner($owner, fn (): Affiliate => createTestAffiliate());
        $foreign = OwnerContext::withOwner($other, fn (): Affiliate => createTestAffiliate());
        $global = OwnerContext::withOwner(null, fn (): Affiliate => createTestAffiliate());
        $reader = app(AffiliateReferenceReader::class);
        $profiles = app(AffiliateProfileReader::class);
        $identity = spl_object_id($owned->getConnection());

        OwnerContext::withOwner($owner, function () use ($reader, $profiles, $owned, $foreign, $global, $identity, $owner): void {
            expect($reader->ownerReference($owned->id, $identity)?->ownerId)->toBe((string) $owner->getKey())
                ->and($reader->ownerReference($foreign->id, $identity, includeGlobal: true))->toBeNull()
                ->and($reader->ownerReference($global->id, $identity))->toBeNull()
                ->and($reader->ownerReference($global->id, $identity, includeGlobal: true)?->id)->toBe($global->id)
                ->and($reader->ownerReference('not-a-uuid', $identity))->toBeNull()
                ->and(OwnerScopeOverride::withoutIncludeGlobal(fn () => $reader->ownerReference($global->id, $identity, includeGlobal: true)))->toBeNull();

            expect(fn () => $reader->ownerReference($owned->id, -1))->toThrow(LogicException::class);

            $profile = $profiles->find($owned->id, $identity);
            expect($profile?->reference->id)->toBe($owned->id)
                ->and($profile?->code)->toBe($owned->code)
                ->and($profile?->handle)->toBe($owned->handle)
                ->and($profiles->find($foreign->id, $identity, includeGlobal: true))->toBeNull()
                ->and($profiles->find($global->id, $identity))->toBeNull()
                ->and($profiles->lock($foreign->id, $identity))->toBeNull()
                ->and($profiles->lock($global->id, $identity))->toBeNull()
                ->and($profiles->lock($owned->id, $identity)?->reference->id)->toBe($owned->id);
        });
    });

    test('identity rejects ambiguous verified emails instead of selecting an arbitrary payee', function (): void {
        $email = 'ambiguous-' . uniqid() . '@example.com';
        merchantSeamVerifiedAffiliate($email);
        merchantSeamVerifiedAffiliate($email);

        expect(app(MerchantIdentity::class)->findIdForEmail($email))->toBeNull();
    });

    test('catalog snapshots programs for mirrors', function (): void {
        $program = merchantSeamProgram();
        $catalog = app(MerchantCatalog::class);

        $snapshot = $catalog->snapshotById((string) $program->getKey());

        expect($snapshot)->not->toBeNull()
            ->and($snapshot->programId)->toBe((string) $program->getKey())
            ->and($snapshot->payload['program_id'])->toBe((string) $program->getKey())
            ->and($catalog->snapshotById((string) Str::uuid()))->toBeNull()
            ->and($catalog->mirrorableProgramIds())->toContain((string) $program->getKey());
    });

    test('ledger voids a posting with balanced money', function (): void {
        $affiliate = createTestAffiliate();
        $draft = merchantSeamDraft((string) $affiliate->getKey());
        $ledger = app(MerchantLedger::class);
        $posted = $ledger->postExternalConversion($draft);

        expect($posted)->not->toBeNull()
            ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'MYR')->first()->holding_minor)->toBe(13485);

        $voided = $ledger->voidPosted('marketplace', $draft->sourceScope, $draft->externalReference, 'merchant refund');

        expect($voided)->not->toBeNull()
            ->and($voided->id)->toBe($posted->id)
            ->and($voided->commissionMinor)->toBe(13485);

        $conversion = AffiliateConversion::query()->withoutOwnerScope()->findOrFail($posted->id);
        $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'MYR')->first()->fresh();

        expect($conversion->status->equals(RejectedConversion::class))->toBeTrue()
            ->and($balance->holding_minor)->toBe(0)
            ->and($balance->available_minor)->toBe(0)
            ->and($balance->lifetime_earnings_minor)->toBe(0);
        expect($ledger->postingsForSourceRef('marketplace', $draft->sourceRef))->toBe([])
            ->and($ledger->postingsForExternalReference($draft->externalReference))->toBe([]);
    });

    test('ledger void returns null for unknown postings', function (): void {
        expect(app(MerchantLedger::class)->voidPosted('marketplace', 'missing', 'missing', 'x'))->toBeNull();
    });

    test('ledger voids an owned posting without an ambient owner context', function (): void {
        config()->set('affiliates.owner.enabled', true);
        config()->set('affiliates.owner.include_global', false);

        $owner = User::query()->create([
            'name' => 'Ledger Owner',
            'email' => 'ledger-owner-' . uniqid() . '@example.com',
            'password' => 'secret',
        ]);

        $affiliate = OwnerContext::withOwner($owner, fn (): Affiliate => createTestAffiliate());
        $draft = merchantSeamDraft((string) $affiliate->getKey());
        $ledger = app(MerchantLedger::class);
        $posted = OwnerContext::withOwner(null, fn (): ?PostedConversion => $ledger->postExternalConversion($draft));

        expect($posted)->not->toBeNull();

        $voided = OwnerContext::withOwner(null, fn (): ?PostedConversion => $ledger->voidPosted(
            'marketplace',
            $draft->sourceScope,
            $draft->externalReference,
            'network reversal'
        ));

        expect($voided)->not->toBeNull()
            ->and($voided->id)->toBe($posted->id);

        $conversion = AffiliateConversion::query()->withoutOwnerScope()->findOrFail($posted->id);

        expect($conversion->status->equals(RejectedConversion::class))->toBeTrue();
    });

    test('external ledger corrections refuse orphaned owner identities', function (string $correction): void {
        config()->set('affiliates.owner.enabled', true);
        config()->set('affiliates.owner.include_global', false);

        $owner = User::query()->create([
            'name' => 'Correction Owner',
            'email' => 'correction-owner-' . uniqid() . '@example.com',
            'password' => 'secret',
        ]);
        $affiliate = OwnerContext::withOwner($owner, fn (): Affiliate => createTestAffiliate());
        $draft = merchantSeamDraft((string) $affiliate->getKey());
        $ledger = app(MerchantLedger::class);
        $posted = OwnerContext::withOwner(null, fn (): ?PostedConversion => $ledger->postExternalConversion($draft));

        expect($posted)->not->toBeNull();
        $conversion = AffiliateConversion::query()->withoutOwnerScope()->findOrFail($posted->id);
        $originalStatus = $conversion->status->getMorphClass();
        $conversion->getConnection()->table($conversion->getTable())->where('id', $posted->id)->update([
            'owner_id' => (string) Str::uuid(),
        ]);

        expect(fn () => OwnerContext::withOwner(null, fn () => match ($correction) {
            'void' => $ledger->voidPosted($draft->source, $draft->sourceScope, $draft->externalReference, 'refund'),
            'adjust' => $ledger->adjustPosted($draft->source, $draft->sourceScope, $draft->externalReference, 'adjustment-1', -100, -10, 'refund'),
        }))->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        expect(AffiliateConversion::query()->withoutOwnerScope()->findOrFail($posted->id)->status->getMorphClass())->toBe($originalStatus)
            ->and(AffiliateConversion::query()->withoutOwnerScope()->where('parent_conversion_id', $posted->id)->count())->toBe(0);
    })->with(['void', 'adjust']);
});
