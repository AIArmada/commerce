<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Contracts\MerchantLedger;
use AIArmada\Affiliates\Data\ExternalConversion;
use AIArmada\Affiliates\Data\PostedConversion;
use AIArmada\Affiliates\Events\AffiliateConversionRecorded;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionReader;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantCorrectionEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventCorrectionClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityClaims;
use AIArmada\Affiliates\Features\Attribution\Api\PromotionCodeAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantCorrection;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionSchedule;
use AIArmada\Affiliates\Features\Conversions\Api\AcceptedExternalConversionAuthorization;
use AIArmada\Affiliates\Features\Conversions\Api\BudgetCommitmentGuard;
use AIArmada\Affiliates\Features\Conversions\Api\VerifiedServicePosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Fraud\Api\FraudApi;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\MoneyNormalizer;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Merchant books for externally-attributed conversions.
 *
 * Commission math arrives resolved on the draft; this service persists
 * the row, runs fraud and accounting, and emits the conversion event.
 * Posting is idempotent on (source, source scope, external reference, event type).
 */
final readonly class ExternalConversionLedger implements MerchantLedger, VerifiedServicePosting
{
    /** @var list<string> */
    private const ACTIVE_POSTING_STATUSES = ['pending', 'approved', 'qualified', 'paid'];

    public function __construct(
        private ApplyConversionAccounting $accounting,
        private FraudApi $fraud,
        private Dispatcher $events,
        private VoidAffiliateConversion $void,
    ) {}

    public function postVerifiedService(string $scopeReference, string $externalReference, string $eventType): PostedConversion
    {
        foreach ([$scopeReference, $externalReference] as $reference) {
            if ($reference === '' || $reference !== mb_trim($reference) || mb_strlen($reference) > 120 || str_contains($reference, "\0")) {
                throw new InvalidArgumentException('Verified service posting requires bounded commercial references.');
            }
        }

        if (! VerifiedMerchantEvent::isPaidServiceType($eventType)
            || ! app()->bound(MerchantEventEvidenceVerifier::class)) {
            throw new InvalidArgumentException('Verified service posting requires a supported paid event and independent source verifier.');
        }

        $evidence = app(MerchantEventEvidenceVerifier::class)->verify($scopeReference, $externalReference, $eventType);

        if ($evidence === null || $evidence->scopeReference !== $scopeReference || $evidence->externalReference !== $externalReference
            || $evidence->eventType !== $eventType || $evidence->revenueMinor <= 0 || $evidence->engineAttributionId === null
            || $evidence->engineTouchAt === null || $evidence->engineTouchAt > $evidence->occurredAt
            || $evidence->occurredAt > CarbonImmutable::now() || $evidence->localOrderId !== null
            || mb_trim($evidence->provider) === '' || mb_trim($evidence->providerEventId) === ''
            || preg_match('/^[A-Z]{3}$/D', $evidence->currency) !== 1) {
            throw new InvalidArgumentException('Service posting requires independently verified engine attribution and payment terms.');
        }

        $evidence->assertAllocation();
        $attributionId = $evidence->engineAttributionId;
        $engineTouch = $evidence->engineTouchAt;
        $owner = OwnerContext::resolveConfigured(OwnerScopeConfigFactory::fromConfig('affiliates.owner'));
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        $connection = (new AffiliateConversion)->getConnection();
        $connectionIdentity = spl_object_id($connection);

        return $connection->transaction(function () use ($evidence, $owner, $connectionIdentity, $attributionId, $engineTouch): PostedConversion {
            $attribution = app(AttributionConversionReader::class)->forOutcome($attributionId, $connectionIdentity);
            $profile = app(AffiliateProfileReader::class)->lock($attribution->affiliateId, $connectionIdentity);

            if ($profile === null || $attribution->ownerType !== $owner?->getMorphClass()
                || $attribution->ownerId !== ($owner === null ? null : (string) $owner->getKey())
                || $profile->reference->ownerType !== $attribution->ownerType || $profile->reference->ownerId !== $attribution->ownerId
                || $attribution->lastReferredAt === null || ! $attribution->lastReferredAt->equalTo($engineTouch)
                || $attribution->affiliateProgramId === null) {
                throw new InvalidArgumentException('Verified service attribution does not match the canonical affiliate and merchant context.');
            }

            $existing = $this->queryPosted(VerifiedServicePosting::SOURCE, $evidence->scopeReference, $evidence->externalReference, $evidence->eventType)->first();
            if ($existing === null && $attribution->expiresAt !== null && $evidence->occurredAt->greaterThanOrEqualTo($attribution->expiresAt)) {
                throw new InvalidArgumentException('Verified service payment occurred outside the attribution window.');
            }

            $claims = app(MerchantEventIdentityClaims::class);
            if ($evidence->networkClickId !== null || $evidence->redemptionReference !== null) {
                $claims->assertPostingRoute($evidence, 'engine', $connectionIdentity);
            } else {
                $claims->assertOrClaim($evidence);
                $claims->bindPosting($evidence, 'engine', $connectionIdentity);
            }

            if ($existing !== null) {
                if ($existing->affiliate_id !== $attribution->affiliateId || $existing->affiliate_program_id !== $attribution->affiliateProgramId
                    || $existing->owner_type !== $attribution->ownerType || $existing->owner_id !== $attribution->ownerId
                    || $existing->source_ref !== $evidence->identityKey()
                    || ($existing->metadata['verified_service_terms'] ?? null) !== $evidence->identityTermsHash()) {
                    throw new InvalidArgumentException('Verified service posting conflicts with an existing obligation.');
                }

                return self::toPostedConversion($existing);
            }

            if (! $profile->commercial || ! $profile->canBeAttributed) {
                throw new InvalidArgumentException('Service posting requires an attributable commercial affiliate.');
            }

            $programs = app(ProgramReferenceReader::class);
            $programId = $attribution->affiliateProgramId;
            $terms = $programs->commissionTerms($programId, $connectionIdentity, $evidence->occurredAt);
            $membership = app(ProgramMembershipReader::class)->lockForEligibility($attribution->affiliateId, $programId, $connectionIdentity);

            if (! $programs->existsForOwner($programId, $attribution->ownerType, $attribution->ownerId, $connectionIdentity)
                || ! $terms->active || $terms->currency !== $evidence->currency || $membership === null || ! $membership->active
                || $membership->approvedAt === null || CarbonImmutable::parse($membership->approvedAt) > $evidence->occurredAt) {
                throw new InvalidArgumentException('Service posting requires an active matching program and approved membership.');
            }

            $context = [
                'program_id' => $programId,
                'event_type' => $evidence->eventType,
                'subject_type' => $attribution->subjectType,
                'subject_key' => $attribution->subjectKey,
            ];

            if ($attribution->subjectType === 'product') {
                $context['product_id'] = $attribution->subjectKey;
            } elseif ($attribution->subjectType === 'category') {
                $context['category_id'] = $attribution->subjectKey;
            }

            $calculation = app(CommissionRuleCalculation::class)->calculate($attribution->affiliateId, $evidence->revenueMinor, $context, $evidence->occurredAt);
            $schedule = $calculation->metadata['schedule'] ?? null;

            if (! is_array($schedule)) {
                throw new RuntimeException('Verified service commission calculation did not return accepted terms.');
            }

            return $this->post(new ExternalConversion(
                source: VerifiedServicePosting::SOURCE,
                sourceScope: $evidence->scopeReference,
                sourceRef: $evidence->identityKey(),
                affiliateId: $attribution->affiliateId,
                revenueMinor: $evidence->revenueMinor,
                currency: $evidence->currency,
                externalReference: $evidence->externalReference,
                commissionMinor: $calculation->finalCommissionMinor,
                occurredAt: $evidence->occurredAt,
                metadata: [
                    'subject_type' => $attribution->subjectType ?? 'service',
                    'verified_service_terms' => $evidence->identityTermsHash(),
                    'verified_service_attribution' => $attribution->id,
                    'verified_service_provider' => $evidence->provider,
                    'verified_service_provider_event_id' => $evidence->providerEventId,
                    'verified_service_schedule' => CommissionSchedule::fromArray($schedule)->toArray(),
                ],
                eventType: $evidence->eventType,
                programId: $programId,
                affiliateLinkId: $attribution->affiliateLinkId,
            )) ?? throw new RuntimeException('Verified service conversion could not be posted.');
        }, attempts: 3);
    }

    public function correctVerifiedService(string $scopeReference, string $externalReference, string $eventType, string $correctionReference): PostedConversion
    {
        foreach ([$scopeReference, $externalReference, $correctionReference] as $reference) {
            if ($reference === '' || $reference !== mb_trim($reference) || mb_strlen($reference) > 120 || str_contains($reference, "\0")) {
                throw new InvalidArgumentException('Verified service correction requires bounded commercial references.');
            }
        }

        if (! app()->bound(MerchantCorrectionEvidenceVerifier::class)) {
            throw new InvalidArgumentException('Verified service correction requires independent source verification.');
        }

        $evidence = app(MerchantCorrectionEvidenceVerifier::class)->verify($scopeReference, $externalReference, $eventType, $correctionReference, 'adjust');

        if ($evidence === null || $evidence->scopeReference !== $scopeReference || $evidence->externalReference !== $externalReference
            || $evidence->eventType !== $eventType || $evidence->correctionReference !== $correctionReference || $evidence->operation !== 'adjust'
            || $evidence->newRevenueMinor < 0 || $evidence->newRevenueMinor >= $evidence->previousRevenueMinor
            || mb_trim($evidence->provider) === '' || mb_trim($evidence->providerCorrectionId) === ''
            || $evidence->occurredAt > CarbonImmutable::now()) {
            throw new InvalidArgumentException('Verified service correction requires matching independent refund evidence.');
        }

        $owner = OwnerContext::resolveConfigured(OwnerScopeConfigFactory::fromConfig('affiliates.owner'));
        OwnerContext::assertResolvedOrExplicitGlobal($owner);
        $connection = (new AffiliateConversion)->getConnection();

        return $connection->transaction(function () use ($owner, $evidence, $connection): PostedConversion {
            $query = $this->queryPosted(VerifiedServicePosting::SOURCE, $evidence->scopeReference, $evidence->externalReference, $evidence->eventType)
                ->where('owner_type', $owner?->getMorphClass())->where('owner_id', $owner?->getKey());
            $original = $query->lockForUpdate()->firstOrFail();
            app(AffiliateAccessGuard::class)->lockForWrite($original->affiliate_id, spl_object_id($connection));

            if (($original->metadata['verified_service_provider'] ?? null) !== $evidence->originalProvider
                || ($original->metadata['verified_service_provider_event_id'] ?? null) !== $evidence->originalProviderEventId
                || $original->commission_currency !== $evidence->currency || $original->occurred_at === null
                || $evidence->occurredAt < $original->occurred_at) {
                throw new InvalidArgumentException('Verified service correction does not match the original payment.');
            }

            app(MerchantEventCorrectionClaims::class)->assertOrClaim($evidence, 'engine');
            app(MerchantEventCorrectionClaims::class)->assertClaimed($evidence, 'engine', spl_object_id($connection));

            $key = self::correctionKey($evidence);
            $terms = self::correctionTerms($evidence);
            $existing = AffiliateConversion::query()->withoutOwnerScope()->where('verified_correction_key', $key)->first();

            if ($existing !== null) {
                if ($existing->parent_conversion_id !== $original->id || ($existing->metadata['verified_service_correction'] ?? null) !== $terms) {
                    throw new InvalidArgumentException('Verified service correction is already bound to different terms.');
                }

                return self::toPostedConversion($existing);
            }

            $companions = AffiliateConversion::query()->where('parent_conversion_id', $original->id)
                ->where('conversion_type', 'adjustment')->lockForUpdate()->get();
            $currentRevenue = MoneyNormalizer::sumMinor([$original->value_minor, ...$companions->pluck('value_minor')->all()]);
            $currentCommission = MoneyNormalizer::sumMinor([$original->commission_minor, ...$companions->pluck('commission_minor')->all()]);
            $schedule = $original->metadata['verified_service_schedule'] ?? null;

            if ($currentRevenue !== $evidence->previousRevenueMinor || ! is_array($schedule)) {
                throw new InvalidArgumentException('Verified service correction conflicts with current revenue or original commission terms.');
            }

            $target = CommissionSchedule::fromArray($schedule)->reprice($evidence->newRevenueMinor);

            return $this->adjust(
                VerifiedServicePosting::SOURCE,
                $evidence->scopeReference,
                $evidence->externalReference,
                $evidence->correctionReference,
                MoneyNormalizer::subtractMinor($evidence->newRevenueMinor, $currentRevenue),
                MoneyNormalizer::subtractMinor($target, $currentCommission),
                'Independently verified service refund',
                $evidence->eventType,
                $evidence,
            ) ?? throw new RuntimeException('Verified service correction could not be posted.');
        }, attempts: 3);
    }

    private static function correctionKey(VerifiedMerchantCorrection $evidence): string
    {
        return $evidence->identityKey();
    }

    private static function correctionTerms(VerifiedMerchantCorrection $evidence): string
    {
        return $evidence->termsHash();
    }

    public function postExternalConversion(ExternalConversion $draft): ?PostedConversion
    {
        if ($draft->source === VerifiedServicePosting::SOURCE
            || (VerifiedMerchantEvent::isPaidServiceType($draft->eventType) && $draft->acceptedLegId === null)) {
            throw new InvalidArgumentException('Verified service events must use the canonical independently verified posting API or an accepted external obligation.');
        }

        return $this->post($draft);
    }

    private function post(ExternalConversion $draft): ?PostedConversion
    {
        if ($draft->participationGrantId !== null && $draft->acceptedLegId === null) {
            throw new InvalidArgumentException('Accepted external participation requires both grant and obligation identities.');
        }

        if ($draft->commissionMinor < 0) {
            throw new InvalidArgumentException('External conversion commission must not be negative.');
        }

        $affiliate = app(AffiliateLifecycleReader::class)->findById($draft->affiliateId);

        if ($affiliate === null) {
            return null;
        }

        $connection = (new AffiliateConversion)->getConnection();

        app(AffiliateAccessGuard::class)->assertConnection(spl_object_id($connection));

        if ((new AffiliateBalance)->getConnection() !== $connection) {
            throw new RuntimeException('External conversion accounting requires a shared database connection.');
        }

        $reference = $affiliate->reference;

        if (($reference->ownerType === null) !== ($reference->ownerId === null)) {
            throw new RuntimeException('External conversion affiliate has an invalid owner reference.');
        }

        $owner = $reference->ownerType === null || $reference->ownerId === null
            ? null
            : EloquentRecordReference::resolve(new RecordReference($reference->ownerType, $reference->ownerId));

        $autoApprove = (bool) config('affiliates.commissions.auto_approve', false);
        $eventType = $draft->eventType;
        $idempotencyKey = self::idempotencyKeyFor($draft->source, $draft->sourceScope, $draft->externalReference, $eventType);
        $attributes = [
            'idempotency_key' => $idempotencyKey,
            'affiliate_id' => $reference->id,
            'affiliate_program_id' => $draft->programId,
            'participation_grant_id' => $draft->participationGrantId,
            'accepted_external_leg_id' => $draft->acceptedLegId,
            'affiliate_link_id' => $draft->affiliateLinkId,
            'affiliate_promotion_code_id' => $draft->affiliatePromotionCodeId,
            'affiliate_code' => $affiliate->code,
            'source_scope' => $draft->sourceScope,
            'source_ref' => $draft->sourceRef,
            'subject_type' => $draft->metadata['subject_type'] ?? 'external_order',
            'subject_key' => $draft->externalReference,
            'external_reference' => $draft->externalReference,
            'conversion_type' => 'external',
            'event_type' => $eventType,
            'subtotal_minor' => $draft->revenueMinor,
            'value_minor' => $draft->revenueMinor,
            'commission_minor' => $draft->commissionMinor,
            'commission_currency' => $draft->currency,
            'status' => $autoApprove ? ApprovedConversion::class : config('affiliates.commissions.default_status', 'pending'),
            'origin' => $draft->source,
            'metadata' => $draft->metadata,
            'occurred_at' => $draft->occurredAt->startOfSecond(),
            'approved_at' => $autoApprove ? CarbonImmutable::now() : null,
            'owner_type' => $reference->ownerType,
            'owner_id' => $reference->ownerId,
        ];

        $conversion = OwnerContext::withOwner($owner, fn (): AffiliateConversion => $connection->transaction(function () use ($attributes, $connection, $reference, $draft): AffiliateConversion {
            $current = app(AffiliateProfileReader::class)->lock($reference->id, spl_object_id($connection));

            if ($current === null || ! $current->reference->matches($reference)) {
                throw new RuntimeException('External conversion affiliate identity or owner changed.');
            }

            $authorization = app()->bound(AcceptedExternalConversionAuthorization::class)
                ? app(AcceptedExternalConversionAuthorization::class)
                : null;

            if ($draft->acceptedLegId !== null || $authorization?->requiresAcceptedLeg($draft->source) === true) {
                if ($authorization === null) {
                    throw new InvalidArgumentException('Accepted external participation authority is not configured.');
                }

                $authorization->assertAccepted($draft, $reference, spl_object_id($connection));
            }

            if ($draft->participationGrantId === null && is_string($attributes['affiliate_program_id'])) {
                $programs = app(ProgramReferenceReader::class);
                $programs->assertSharedConnection(spl_object_id($connection));
                $programs->assertReadable($attributes['affiliate_program_id']);
            }

            if (is_string($attributes['affiliate_link_id'])
                && (! is_string($attributes['affiliate_program_id'])
                    || ! app(TrackingLinkReader::class)->lockExternalReferral($attributes['affiliate_link_id'], $reference->id, $attributes['affiliate_program_id'], spl_object_id($connection), $draft->participationGrantId))) {
                throw new InvalidArgumentException('The external referral does not belong to the affiliate and canonical program.');
            }

            if (is_string($attributes['affiliate_promotion_code_id'])
                && (! is_string($attributes['affiliate_program_id'])
                    || ! app(PromotionCodeAdministration::class)->lockForConversion($attributes['affiliate_promotion_code_id'], $reference->id, $attributes['affiliate_program_id'], $attributes['source_scope'], $attributes['external_reference'], $attributes['event_type'], $attributes['value_minor'], $attributes['commission_currency'], $attributes['occurred_at'], $attributes['idempotency_key'], spl_object_id($connection), $draft->participationGrantId))) {
                throw new InvalidArgumentException('The external promotion code does not belong to the affiliate, program and scope.');
            }

            $attributes['affiliate_code'] = $current->code;
            $conversion = $this->createIdempotent($attributes);
            $this->assertPostingIdentity($conversion, $attributes);

            if (! $conversion->wasRecentlyCreated) {
                return $conversion;
            }

            if (! $this->fraud->analyzeConversion((string) $conversion->getKey())->allowed) {
                if (! $conversion->update(['status' => RejectedConversion::class])) {
                    throw new RuntimeException('External conversion fraud rejection was cancelled.');
                }
            }

            $this->accounting->handle($conversion);

            if (! $conversion->status->equals(RejectedConversion::class)) {
                if ($conversion->affiliate_link_id !== null) {
                    app(TrackingLinkAdministration::class)->recordConversion($conversion->affiliate_link_id);
                }

                $conversionData = $conversion->toData();
                $connection->afterCommit(fn () => $this->events->dispatch(new AffiliateConversionRecorded($conversionData)));
            }

            return $conversion;
        }, attempts: 3));

        return self::toPostedConversion($conversion->fresh() ?? $conversion);
    }

    public function findPosted(string $source, string $sourceRef): ?PostedConversion
    {
        $conversion = AffiliateConversion::query()
            ->withoutOwnerScope()
            ->where('origin', $source)
            ->where('source_ref', $sourceRef)
            ->where('conversion_type', 'external')
            ->orderBy('id')
            ->first();

        return $conversion instanceof AffiliateConversion ? self::toPostedConversion($conversion) : null;
    }

    public function findPosting(string $source, string $sourceScope, string $externalReference, string $eventType = 'purchase'): ?PostedConversion
    {
        $conversion = $this->queryPosted($source, $sourceScope, $externalReference, $eventType)->first();

        return $conversion instanceof AffiliateConversion ? self::toPostedConversion($conversion) : null;
    }

    public function voidPosted(string $source, string $sourceScope, string $externalReference, string $reason, string $eventType = 'purchase'): ?PostedConversion
    {
        if ($source === VerifiedServicePosting::SOURCE) {
            throw new InvalidArgumentException('Verified service refunds require the independent correction API.');
        }

        $conversion = $this->queryPosted($source, $sourceScope, $externalReference, $eventType)->first();

        if (! $conversion instanceof AffiliateConversion) {
            return null;
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($conversion->owner_type, $conversion->owner_id);

        OwnerContext::withOwner($owner, fn (): AffiliateConversion => $this->void->handle($conversion, $reason));

        $settled = AffiliateConversion::query()->withoutOwnerScope()->whereKey($conversion->getKey())->firstOrFail();

        return self::toPostedConversion($settled);
    }

    public function adjustPosted(
        string $source,
        string $sourceScope,
        string $externalReference,
        string $adjustmentReference,
        int $deltaRevenueMinor,
        int $deltaCommissionMinor,
        string $reason,
        string $eventType = 'purchase',
    ): ?PostedConversion {
        if ($source === VerifiedServicePosting::SOURCE) {
            throw new InvalidArgumentException('Verified service refunds require the independent correction API.');
        }

        return $this->adjust($source, $sourceScope, $externalReference, $adjustmentReference, $deltaRevenueMinor, $deltaCommissionMinor, $reason, $eventType);
    }

    private function adjust(
        string $source,
        string $sourceScope,
        string $externalReference,
        string $adjustmentReference,
        int $deltaRevenueMinor,
        int $deltaCommissionMinor,
        string $reason,
        string $eventType,
        ?VerifiedMerchantCorrection $verifiedCorrection = null,
    ): ?PostedConversion {
        if (mb_trim($adjustmentReference) === '') {
            throw new InvalidArgumentException('Adjustments require a non-empty reference.');
        }

        $original = $this->queryPosted($source, $sourceScope, $externalReference, $eventType)->first();

        if (! $original instanceof AffiliateConversion) {
            return null;
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($original->owner_type, $original->owner_id);

        $connection = $original->getConnection();

        return OwnerContext::withOwner($owner, fn (): PostedConversion => $connection->transaction(function () use ($original, $adjustmentReference, $deltaRevenueMinor, $deltaCommissionMinor, $reason, $verifiedCorrection): PostedConversion {
            $locked = AffiliateConversion::query()->whereKey($original->getKey())->lockForUpdate()->firstOrFail();
            $key = hash('sha256', implode('|', ['adjustment', (string) $locked->getKey(), $adjustmentReference]));
            $existing = AffiliateConversion::query()->where('idempotency_key', $key)->first();

            if ($existing instanceof AffiliateConversion) {
                if ($existing->parent_conversion_id !== (string) $locked->getKey()
                    || (int) $existing->value_minor !== $deltaRevenueMinor
                    || (int) $existing->commission_minor !== $deltaCommissionMinor
                    || ($verifiedCorrection !== null && ($existing->metadata['verified_service_correction'] ?? null) !== self::correctionTerms($verifiedCorrection))) {
                    throw new InvalidArgumentException('Adjustment reference conflicts with an existing posting.');
                }

                return self::toPostedConversion($existing);
            }

            if ($locked->status->equals(RejectedConversion::class) || $locked->status->equals(ReversedConversion::class)) {
                throw new InvalidArgumentException('Terminal conversions cannot be adjusted.');
            }

            $locked->assertNotReservedByOpenPayout();

            if ($locked->accepted_external_leg_id !== null) {
                if (! app()->bound(AcceptedExternalConversionAuthorization::class)) {
                    throw new InvalidArgumentException('Accepted external correction authority is not configured.');
                }

                app(AcceptedExternalConversionAuthorization::class)->assertAdjustment($locked->accepted_external_leg_id, (string) $locked->affiliate_id, $adjustmentReference, $deltaRevenueMinor, $deltaCommissionMinor, spl_object_id($locked->getConnection()));
            }

            $children = AffiliateConversion::query()->where('parent_conversion_id', $locked->getKey())
                ->where('conversion_type', 'adjustment')->lockForUpdate()->get();

            foreach ($children as $child) {
                $child->assertNotReservedByOpenPayout();
            }

            if (MoneyNormalizer::sumMinor([$locked->value_minor, ...$children->pluck('value_minor')->all(), $deltaRevenueMinor]) < 0
                || MoneyNormalizer::sumMinor([$locked->commission_minor, ...$children->pluck('commission_minor')->all(), $deltaCommissionMinor]) < 0) {
                throw new InvalidArgumentException('An adjustment cannot reduce net conversion amounts below zero.');
            }

            $adjustment = $this->createIdempotent([
                'idempotency_key' => $key,
                'verified_correction_key' => $verifiedCorrection === null ? null : self::correctionKey($verifiedCorrection),
                'affiliate_id' => $locked->affiliate_id,
                'affiliate_program_id' => $locked->affiliate_program_id,
                'participation_grant_id' => $locked->participation_grant_id,
                'accepted_external_leg_id' => $locked->accepted_external_leg_id,
                'affiliate_link_id' => $locked->affiliate_link_id,
                'affiliate_promotion_code_id' => $locked->affiliate_promotion_code_id,
                'affiliate_code' => $locked->affiliate_code,
                'parent_conversion_id' => $locked->getKey(),
                'conversion_type' => 'adjustment',
                'event_type' => $locked->event_type,
                'origin' => $locked->origin,
                'source_scope' => $locked->source_scope,
                'source_ref' => $locked->source_ref,
                'external_reference' => $locked->external_reference,
                'subject_type' => $locked->subject_type,
                'subject_key' => $locked->subject_key,
                'subject_id' => $locked->subject_id,
                'subject_instance' => $locked->subject_instance,
                'subject_title_snapshot' => $locked->subject_title_snapshot,
                'subtotal_minor' => $deltaRevenueMinor,
                'value_minor' => $deltaRevenueMinor,
                'commission_minor' => $deltaCommissionMinor,
                'commission_currency' => $locked->commission_currency,
                'status' => $locked->status->equals(PaidConversion::class) ? ApprovedConversion::class : $locked->status::class,
                'owner_type' => $locked->owner_type,
                'owner_id' => $locked->owner_id,
                'occurred_at' => $verifiedCorrection->occurredAt ?? CarbonImmutable::now(),
                'metadata' => [
                    'adjustment_reference' => $adjustmentReference,
                    'adjustment_reason' => $reason,
                    ...($verifiedCorrection === null ? [] : ['verified_service_correction' => self::correctionTerms($verifiedCorrection)]),
                ],
            ]);

            if ($adjustment->wasRecentlyCreated) {
                $this->accounting->applyAdjustment($adjustment, $locked);
                app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $locked->getKey());
            }

            return self::toPostedConversion($adjustment->refresh());
        }, attempts: 3));
    }

    public function postingsForSourceRef(string $source, string $sourceRef): array
    {
        return AffiliateConversion::query()
            ->withoutOwnerScope()
            ->where('origin', $source)
            ->where('source_ref', $sourceRef)
            ->whereIn('status', self::ACTIVE_POSTING_STATUSES)
            ->whereIn('conversion_type', ['external', 'adjustment'])
            ->get(['commission_currency', 'value_minor', 'commission_minor', 'external_reference', 'conversion_type', 'event_type'])
            ->map(fn (AffiliateConversion $row): array => [
                'commission_currency' => $row->commission_currency,
                'value_minor' => (int) $row->value_minor,
                'commission_minor' => (int) $row->commission_minor,
                'external_reference' => $row->external_reference,
                'conversion_type' => $row->conversion_type,
                'event_type' => $row->event_type,
            ])
            ->all();
    }

    public function postingsForExternalReference(string $externalReference): array
    {
        return AffiliateConversion::query()
            ->withoutOwnerScope()
            ->where('external_reference', $externalReference)
            ->whereIn('status', self::ACTIVE_POSTING_STATUSES)
            ->get(['origin', 'source_scope', 'source_ref', 'commission_currency', 'commission_minor', 'event_type'])
            ->map(fn (AffiliateConversion $row): array => [
                'origin' => $row->origin,
                'event_type' => $row->event_type,
                'source_scope' => $row->source_scope,
                'source_ref' => $row->source_ref,
                'commission_currency' => $row->commission_currency,
                'commission_minor' => (int) $row->commission_minor,
            ])
            ->all();
    }

    /**
     * @param  list<string>  $externalReferences
     * @return array<string, array<int, array{origin: string|null, source_scope: string|null, source_ref: string|null, commission_currency: string|null, commission_minor: int, event_type: string}>>
     */
    public function postingsForExternalReferences(array $externalReferences): array
    {
        $references = array_values(array_unique(array_filter($externalReferences, static fn (string $reference): bool => $reference !== '')));

        if ($references === []) {
            return [];
        }

        $grouped = [];

        foreach ($references as $reference) {
            $grouped[$reference] = [];
        }

        $rows = AffiliateConversion::query()
            ->withoutOwnerScope()
            ->whereIn('external_reference', $references)
            ->whereIn('status', self::ACTIVE_POSTING_STATUSES)
            ->get(['external_reference', 'origin', 'source_scope', 'source_ref', 'commission_currency', 'commission_minor', 'event_type']);

        foreach ($rows as $row) {
            $reference = (string) $row->external_reference;
            $grouped[$reference][] = [
                'origin' => $row->origin,
                'event_type' => $row->event_type,
                'source_scope' => $row->source_scope,
                'source_ref' => $row->source_ref,
                'commission_currency' => $row->commission_currency,
                'commission_minor' => (int) $row->commission_minor,
            ];
        }

        return $grouped;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createIdempotent(array $attributes): AffiliateConversion
    {
        $existing = AffiliateConversion::query()
            ->withoutOwnerScope()
            ->where('idempotency_key', $attributes['idempotency_key'])
            ->first();

        if ($existing instanceof AffiliateConversion) {
            $existing->wasRecentlyCreated = false;

            return $existing;
        }

        try {
            $conversion = (new AffiliateConversion)->getConnection()->transaction(function () use ($attributes): AffiliateConversion {
                $conversion = new AffiliateConversion;
                if (! $conversion->forceFill($attributes)->save()) {
                    throw new RuntimeException('External conversion posting was cancelled.');
                }

                return $conversion;
            }, attempts: 1);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = AffiliateConversion::query()
                ->withoutOwnerScope()
                ->where('idempotency_key', $attributes['idempotency_key'])
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            $existing->wasRecentlyCreated = false;

            return $existing;
        }

        $conversion->wasRecentlyCreated = true;

        return $conversion;
    }

    /** @param array<string, mixed> $attributes */
    private function assertPostingIdentity(AffiliateConversion $conversion, array $attributes): void
    {
        if ($conversion->occurred_at === null || ! $conversion->occurred_at->equalTo($attributes['occurred_at'])) {
            throw new InvalidArgumentException('External conversion occurrence time conflicts with an existing posting.');
        }

        foreach (['origin', 'source_scope', 'source_ref', 'external_reference', 'affiliate_id', 'affiliate_program_id', 'participation_grant_id', 'accepted_external_leg_id', 'affiliate_link_id', 'affiliate_promotion_code_id', 'conversion_type', 'event_type', 'owner_type', 'owner_id', 'value_minor', 'commission_minor', 'commission_currency'] as $field) {
            if ((string) $conversion->getAttribute($field) !== (string) $attributes[$field]) {
                throw new InvalidArgumentException('External conversion idempotency key conflicts with an existing posting.');
            }
        }
    }

    /**
     * @return Builder<AffiliateConversion>
     */
    private function queryPosted(string $source, string $sourceScope, string $externalReference, string $eventType): Builder
    {
        return AffiliateConversion::query()
            ->withoutOwnerScope()
            ->where('idempotency_key', self::idempotencyKeyFor($source, $sourceScope, $externalReference, $eventType))
            ->where('origin', $source)
            ->where('source_scope', $sourceScope)
            ->where('external_reference', $externalReference)
            ->where('event_type', $eventType)
            ->where('conversion_type', 'external');
    }

    private static function idempotencyKeyFor(string $source, string $sourceScope, string $externalReference, string $eventType): string
    {
        if (mb_trim($source) === '' || mb_trim($sourceScope) === '' || mb_trim($externalReference) === '' || mb_trim($eventType) === '') {
            throw new InvalidArgumentException('An external posting requires a source, source scope, external reference and event type.');
        }

        return hash('sha256', json_encode([$source, $sourceScope, $externalReference, $eventType], JSON_THROW_ON_ERROR));
    }

    private static function toPostedConversion(AffiliateConversion $conversion): PostedConversion
    {
        return new PostedConversion(
            id: (string) $conversion->getKey(),
            affiliateCode: (string) $conversion->affiliate_code,
            commissionMinor: (int) $conversion->commission_minor,
            commissionCurrency: (string) $conversion->commission_currency,
            status: $conversion->status->getMorphClass(),
        );
    }
}
