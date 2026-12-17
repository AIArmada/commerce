<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Data\AffiliateConversionData;
use AIArmada\Affiliates\Data\AffiliateOutcomeDisposition;
use AIArmada\Affiliates\Data\AffiliateOutcomeResult;
use AIArmada\Affiliates\Events\AffiliateConversionRecorded;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionReader;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionRecord;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionPricing;
use AIArmada\Affiliates\Features\Conversions\Api\OutcomePosting;
use AIArmada\Affiliates\Features\Conversions\Api\VerifiedServicePosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Fraud\Api\FraudApi;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalMaintenance;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalStatus;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\Api\ConversionBeneficiary;
use AIArmada\Affiliates\Features\Identity\Api\ConversionBeneficiaryReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\Affiliates\Features\Programs\Api\TrackingProgramGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * Record an attributed non-cart conversion.
 *
 * Cart conversions use RecordAffiliateConversion, while referral, signup, and
 * engagement flows need the same conversion ledger without a cart aggregate.
 *
 * Identity: the caller supplies a bounded caller-owned namespaced business
 * key (for example `share-outcome:signup:user:{uuid}`). The package hashes the
 * exact validated identity (`sha256(businessKey)`) for the unique
 * `idempotency_key`, independent of affiliate/link. Lookup, insertion, and
 * collision recovery all use that same hash. Replays return the stored row
 * untouched — the original winning affiliate/owner/attribution is preserved.
 *
 * Transaction: one same-connection transaction covers insertion (via a
 * savepoint for PostgreSQL-safe unique recovery), persisted fraud-rule
 * signal writes on the real inserted conversion, rejection marking, and
 * accounting. Replays perform zero writes and rerun neither fraud nor
 * accounting. Events dispatch after commit only, gated by the payload
 * `dispatch_event` flag. Caller-level retry is safe: re-entry returns
 * `Replayed` via the idempotency preflight.
 */
final readonly class RecordAffiliateOutcome implements OutcomePosting
{
    public function __construct(
        private Dispatcher $events,
        private ApplyConversionAccounting $accounting,
        private FraudApi $fraud,
        private AttributionConversionReader $attributions,
        private TrackingProgramGuard $programs,
    ) {}

    public function post(?string $attributionId, string $conversionType, string $businessKey, array $payload = [], ?string $affiliateId = null, array $provenance = []): AffiliateOutcomeResult
    {
        return $this->record($attributionId, $conversionType, $businessKey, $payload, $affiliateId, $provenance);
    }

    public function postInherited(string $sourceBusinessKey, string $conversionType, string $businessKey, array $payload = [], array $provenance = []): AffiliateOutcomeResult
    {
        return $this->record(null, $conversionType, $businessKey, $payload, null, $provenance, $sourceBusinessKey);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $provenance
     */
    private function record(?string $attributionId, string $conversionType, string $businessKey, array $payload, ?string $affiliateId, array $provenance, ?string $sourceBusinessKey = null): AffiliateOutcomeResult
    {
        $conversionType = mb_trim($conversionType);
        $businessKey = mb_trim($businessKey);

        if ($conversionType === '' || mb_strlen($conversionType) > 64) {
            throw new InvalidArgumentException('Conversion type must be a non-empty string of at most 64 characters.');
        }

        if (mb_strtolower($conversionType) === RecordAffiliateAward::CONVERSION_TYPE) {
            throw new InvalidArgumentException('Fixed monetary awards must be recorded through RecordAffiliateAward.');
        }

        if ($businessKey === '' || mb_strlen($businessKey) > 191 || str_contains($businessKey, "\0")) {
            throw new InvalidArgumentException('Business key must be a non-empty caller-owned namespaced identity of at most 191 characters.');
        }

        /** @var array{id: string, business_key: string, affiliate_id: string, attribution_id: string, occurred_at: CarbonImmutable}|null $inheritedSource */
        $inheritedSource = null;
        $inheritedSourceModel = null;

        if ($sourceBusinessKey !== null) {
            $sourceBusinessKey = mb_trim($sourceBusinessKey);

            if ($sourceBusinessKey === '' || mb_strlen($sourceBusinessKey) > 191 || str_contains($sourceBusinessKey, "\0") || $sourceBusinessKey === $businessKey) {
                throw new InvalidArgumentException('Source business key must be a non-empty caller-owned namespaced identity of at most 191 characters and must differ from the child business key.');
            }

            $sourceQuery = AffiliateConversion::query()->where('idempotency_key', hash('sha256', $sourceBusinessKey));

            if (! OwnerContext::isExplicitGlobal()) {
                $sourceQuery->forOwner(OwnerContext::resolve(), includeGlobal: true);
            }

            $source = $sourceQuery->first();

            if (! $source instanceof AffiliateConversion || $source->affiliate_attribution_id === null) {
                throw new InvalidArgumentException('Inherited outcome source was not found for the current owner.');
            }

            if ($source->occurred_at === null) {
                throw new InvalidArgumentException('Inherited outcome source has no occurrence time.');
            }

            $inheritedSourceModel = $source;
            $inheritedSource = [
                'id' => (string) $source->getKey(),
                'business_key' => $sourceBusinessKey,
                'affiliate_id' => (string) $source->affiliate_id,
                'attribution_id' => (string) $source->affiliate_attribution_id,
                'occurred_at' => CarbonImmutable::instance($source->occurred_at),
            ];
            $attributionId = $inheritedSource['attribution_id'];
            $affiliateId = $inheritedSource['affiliate_id'];

            foreach (['affiliate_id' => $inheritedSource['affiliate_id'], 'affiliate_attribution_id' => $inheritedSource['attribution_id']] as $key => $expected) {
                foreach ([$provenance, $payload] as $values) {
                    if (! array_key_exists($key, $values) || $values[$key] === null) {
                        continue;
                    }

                    if ((! is_string($values[$key]) && ! is_int($values[$key])) || (string) $values[$key] !== $expected) {
                        throw new InvalidArgumentException(sprintf('Inherited outcome reference [%s] must match the persisted source.', $key));
                    }
                }
            }

            if ($this->resolveOccurredAt($payload)->lessThan($inheritedSource['occurred_at'])) {
                throw new InvalidArgumentException('Inherited outcome occurrence must not precede its source outcome.');
            }
        }

        $connection = (new AffiliateConversion)->getConnection();
        $attribution = $attributionId === null
            ? null
            : $this->attributions->forOutcome($attributionId, spl_object_id($connection));

        if ($attribution !== null) {
            if ($affiliateId !== null && $affiliateId !== $attribution->affiliateId) {
                throw new InvalidArgumentException('Outcome affiliate must match the persisted attribution.');
            }

            $affiliateId = $attribution->affiliateId;
        }

        $affiliate = $affiliateId === null ? null : app(ConversionBeneficiaryReader::class)->find($affiliateId, spl_object_id($connection), includeGlobal: true);

        if ($affiliate === null) {
            return new AffiliateOutcomeResult(AffiliateOutcomeDisposition::NoAffiliate, null);
        }

        $this->assertSameConnection();

        if ($attribution instanceof AttributionConversionRecord) {
            $this->assertSameOwner($attribution, $affiliate);
            $this->assertAttributionReferences($attribution, $affiliate, $payload, $provenance);
        } else {
            $this->assertStandaloneReferences($affiliate, $payload, $provenance);
        }

        $subjectKey = $this->mergedValue($provenance, $payload, $attribution, 'subject_key');
        $origin = $this->mergedValue($provenance, $payload, $attribution, 'origin');

        if ($origin === VerifiedServicePosting::SOURCE) {
            throw new InvalidArgumentException('Verified service events require the independent posting API.');
        }

        if ($attribution === null && ($subjectKey === null || $subjectKey === '')) {
            throw new InvalidArgumentException('Attribution-free outcomes require an explicit subject_key.');
        }

        if ($attribution === null && ($origin === null || $origin === '')) {
            throw new InvalidArgumentException('Attribution-free outcomes require an explicit origin.');
        }

        $idempotencyKey = hash('sha256', $businessKey);
        $dispatchEvent = (bool) Arr::get($payload, 'dispatch_event', true);

        $metadata = Arr::get($payload, 'metadata', []);

        if (! is_array($metadata)) {
            $metadata = [];
        }

        $metadata = Arr::except($metadata, [
            'affiliate_id', 'affiliate_code', 'affiliate_attribution_id',
            'subject_type', 'subject_key', 'subject_id', 'subject_instance',
            'subject_title_snapshot', 'origin', 'voucher_code', 'program_id',
            'inherited_source_business_key', 'inherited_source_conversion_id',
        ]);

        $externalReference = Arr::get($payload, 'external_reference');

        if (is_string($externalReference)) {
            $externalReference = mb_trim($externalReference);
            $externalReference = $externalReference === '' ? null : mb_substr($externalReference, 0, 120);
        } else {
            $externalReference = null;
        }

        if ($externalReference === null) {
            $externalReference = mb_substr($businessKey, 0, 120);
        }

        $linkId = $this->mergedValue($provenance, $payload, $attribution, 'affiliate_link_id');
        $programId = $this->mergedValue($provenance, $payload, $attribution, 'affiliate_program_id');
        $occurredAt = $this->resolveOccurredAt($payload);
        $sharerUserId = $this->mergedValue($provenance, $payload, $attribution, 'sharer_user_id');
        $actorUserId = $this->mergedValue($provenance, $payload, $attribution, 'actor_user_id');

        $beneficiaryOwner = OwnerContext::fromTypeAndId($affiliate->reference->ownerType, $affiliate->reference->ownerId);
        $callerOwner = OwnerContext::resolve();
        $callerIsExplicitGlobal = OwnerContext::isExplicitGlobal();
        $existingConversionQuery = static function () use ($callerIsExplicitGlobal, $callerOwner, $idempotencyKey) {
            $query = AffiliateConversion::query()->where('idempotency_key', $idempotencyKey);

            return $callerIsExplicitGlobal ? $query : $query->forOwner($callerOwner, includeGlobal: true);
        };

        $earlyExisting = $existingConversionQuery()->first();
        $earlyCommitted = null;

        if ($earlyExisting instanceof AffiliateConversion) {
            $this->assertReplayMatchesPosting(
                $earlyExisting,
                $inheritedSourceModel,
                $inheritedSource['business_key'] ?? null,
            );
            $earlyCommitted = [
                'disposition' => AffiliateOutcomeDisposition::Replayed,
                'conversion_id' => (string) $earlyExisting->getKey(),
            ];
        }

        /** @var array{disposition: AffiliateOutcomeDisposition, conversion_id: string} $committed */
        $committed = $earlyCommitted ?? OwnerContext::withOwner($beneficiaryOwner, fn (): array => $connection->transaction(function () use (
            $connection,
            $affiliate,
            $attribution,
            $conversionType,
            $idempotencyKey,
            $externalReference,
            $metadata,
            $payload,
            $provenance,
            $subjectKey,
            $origin,
            $linkId,
            $programId,
            $sharerUserId,
            $actorUserId,
            $occurredAt,
            $existingConversionQuery,
            $inheritedSource
        ): array {
            $lockedInheritedSource = null;
            $inheritedSourceOccurredAt = null;

            if ($inheritedSource !== null) {
                $lockedInheritedSource = $this->lockInheritedSource($inheritedSource);
            }

            $locked = app(ConversionBeneficiaryReader::class)->lock([$affiliate->reference->id], spl_object_id($connection), includeGlobal: true);
            $affiliate = $locked[$affiliate->reference->id];

            if ($attribution !== null) {
                $this->assertSameOwner($attribution, $affiliate);
            }

            $lockedAttribution = $attribution !== null
                ? $this->attributions->lockForOutcome($attribution->id, spl_object_id($connection))
                : null;

            $existing = $existingConversionQuery()->lockForUpdate()->first();

            if ($existing instanceof AffiliateConversion) {
                $this->assertReplayMatchesPosting(
                    $existing,
                    $lockedInheritedSource['source'] ?? null,
                    $inheritedSource['business_key'] ?? null,
                );

                return [
                    'disposition' => AffiliateOutcomeDisposition::Replayed,
                    'conversion_id' => (string) $existing->getKey(),
                ];
            }

            if ($lockedAttribution !== null) {
                if ($lockedAttribution->affiliateId !== $attribution->affiliateId
                    || $lockedAttribution->affiliateProgramId !== $attribution->affiliateProgramId
                    || $lockedAttribution->affiliateLinkId !== $attribution->affiliateLinkId) {
                    throw new InvalidArgumentException('Persisted attribution changed during outcome recording.');
                }

                $this->assertSameOwner($lockedAttribution, $affiliate);

                if ($lockedInheritedSource !== null) {
                    $inheritedSourceOccurredAt = $this->assertInheritedSource($lockedInheritedSource['source'], $lockedAttribution, $affiliate, spl_object_id($connection));

                    if ($occurredAt->lessThan($inheritedSourceOccurredAt)) {
                        throw new InvalidArgumentException('Inherited outcome occurrence must not precede its source outcome.');
                    }
                } elseif ($lockedAttribution->expiresAt !== null && $occurredAt->greaterThanOrEqualTo($lockedAttribution->expiresAt)) {
                    throw new InvalidArgumentException('Outcome attribution has expired at the occurrence.');
                }

                $attribution = $lockedAttribution;

                $subjectKey = $this->mergedValue($provenance, $payload, $lockedAttribution, 'subject_key');
                $origin = $this->mergedValue($provenance, $payload, $lockedAttribution, 'origin');
                $sharerUserId = $this->mergedValue($provenance, $payload, $lockedAttribution, 'sharer_user_id');
                $actorUserId = $this->mergedValue($provenance, $payload, $lockedAttribution, 'actor_user_id');

                if ($origin === VerifiedServicePosting::SOURCE) {
                    throw new InvalidArgumentException('Verified service events require the independent posting API.');
                }
            }

            if ($lockedInheritedSource !== null) {
                $sourceLinkId = $lockedInheritedSource['source']->affiliate_link_id !== null ? (string) $lockedInheritedSource['source']->affiliate_link_id : null;
                $linkId = $sourceLinkId;
                $programId = $lockedInheritedSource['source']->affiliate_program_id !== null ? (string) $lockedInheritedSource['source']->affiliate_program_id : null;
                $metadata['inherited_source_business_key'] = $lockedInheritedSource['business_key'];
                $metadata['inherited_source_conversion_id'] = (string) $lockedInheritedSource['source']->getKey();
            }

            $conversion = new AffiliateConversion([
                'idempotency_key' => $idempotencyKey,
                'affiliate_id' => $affiliate->reference->id,
                'affiliate_attribution_id' => $attribution?->id,
                'affiliate_program_id' => $programId,
                'affiliate_code' => $affiliate->code,
                'subject_type' => Arr::get($payload, 'subject_type', $attribution?->subjectType),
                'subject_key' => $subjectKey !== '' ? $subjectKey : null,
                'subject_instance' => Arr::get($payload, 'subject_instance', $attribution?->subjectInstance),
                'subject_title_snapshot' => Arr::get($payload, 'subject_title_snapshot', $attribution?->subjectTitleSnapshot),
                'subject_id' => Arr::get($payload, 'subject_id', $attribution?->subjectId),
                'affiliate_link_id' => $linkId,
                'external_reference' => $externalReference,
                'commission_override' => Arr::get($payload, 'commission_override', $attribution?->commissionOverride),
                'upline_levels' => Arr::get($payload, 'upline_levels', $attribution?->uplineLevels),
                'conversion_type' => $conversionType,
                'subtotal_minor' => (int) Arr::get($payload, 'subtotal_minor', 0),
                'value_minor' => (int) Arr::get($payload, 'value_minor', 0),
                'commission_minor' => $affiliate->commercial
                    ? app(CommissionPricing::class)->clamp((int) Arr::get($payload, 'commission_minor', 0))
                    : 0,
                'commission_currency' => (string) Arr::get($payload, 'commission_currency', config('affiliates.currency.default', 'MYR')),
                'status' => Arr::get($payload, 'status', config('affiliates.commissions.default_status', 'pending')),
                'channel' => Arr::get($payload, 'channel'),
                'origin' => $origin !== '' ? $origin : null,
                'sharer_user_id' => $sharerUserId,
                'actor_user_id' => $actorUserId,
                'metadata' => $metadata,
                'occurred_at' => $occurredAt,
                'approved_at' => Arr::get($payload, 'approved_at'),
            ]);
            $conversion->forceFill([
                'owner_type' => $affiliate->reference->ownerType,
                'owner_id' => $affiliate->reference->ownerId,
            ]);

            $canonicalProgramId = $this->resolveCanonicalProgramId($lockedAttribution ?? $attribution, $linkId, $programId, $affiliate->reference->id, spl_object_id($connection));

            if ($canonicalProgramId !== null) {
                $linkForEligibility = null;

                if ($lockedInheritedSource !== null) {
                    $sourceLinkId = $lockedInheritedSource['source']->affiliate_link_id !== null ? (string) $lockedInheritedSource['source']->affiliate_link_id : null;
                    $linkForEligibility = $this->inheritedMatchingLinkId($sourceLinkId, $canonicalProgramId, $affiliate->reference->id, spl_object_id($connection));
                } elseif ($lockedAttribution !== null) {
                    $linkForEligibility = $this->matchingLinkId($lockedAttribution->affiliateLinkId, $canonicalProgramId, $affiliate->reference->id, spl_object_id($connection));
                } elseif (is_string($linkId)) {
                    $linkForEligibility = $this->matchingLinkId($linkId, $canonicalProgramId, $affiliate->reference->id, spl_object_id($connection));
                }

                try {
                    $this->programs->lockEligibleForTracking(
                        $affiliate->reference->id,
                        $canonicalProgramId,
                        spl_object_id($connection),
                        $inheritedSourceOccurredAt ?? $occurredAt,
                        $linkForEligibility,
                    );
                } catch (AuthorizationException) {
                    throw new InvalidArgumentException('Outcome program is not eligible for this affiliate.');
                }
            }

            $conversion->affiliate_program_id = $canonicalProgramId;

            try {
                $connection->transaction(static function () use ($conversion): void {
                    if (! $conversion->save()) {
                        throw new RuntimeException('Affiliate outcome persistence was vetoed.');
                    }
                }, 1);
            } catch (QueryException $exception) {
                if (! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }

                $raced = $existingConversionQuery()->first();

                if (! $raced instanceof AffiliateConversion) {
                    throw $exception;
                }

                $this->assertReplayMatchesPosting(
                    $raced,
                    $lockedInheritedSource['source'] ?? null,
                    $inheritedSource['business_key'] ?? null,
                );

                return [
                    'disposition' => AffiliateOutcomeDisposition::Replayed,
                    'conversion_id' => (string) $raced->getKey(),
                ];
            }

            $fraudVerdict = $this->fraud->analyzeConversion((string) $conversion->getKey());
            $rejected = ! $fraudVerdict->allowed;

            if ($rejected) {
                if (! $conversion->update(['status' => RejectedConversion::class])) {
                    throw new RuntimeException('Affiliate outcome rejection was vetoed.');
                }
                $conversion->refresh();
            }

            $this->accounting->handle($conversion);

            return [
                'disposition' => $rejected ? AffiliateOutcomeDisposition::Rejected : AffiliateOutcomeDisposition::Created,
                'conversion_id' => (string) $conversion->getKey(),
            ];
        }, 3));

        $stored = AffiliateConversion::query()->whereKey($committed['conversion_id'])->firstOrFail();
        $result = new AffiliateOutcomeResult(
            $committed['disposition'],
            $stored->toData(),
        );

        if ($dispatchEvent) {
            $conversionData = $result->conversion;
            $connection->afterCommit(function () use ($conversionData): void {
                if ($conversionData instanceof AffiliateConversionData) {
                    $this->events->dispatch(new AffiliateConversionRecorded($conversionData));
                }
            });
        }

        return $result;
    }

    /** @param array<string, mixed> $payload */
    private function resolveOccurredAt(array $payload): CarbonImmutable
    {
        $at = $payload['occurred_at'] ?? null;

        if ($at instanceof DateTimeInterface) {
            return CarbonImmutable::instance($at);
        }

        return is_string($at) && $at !== '' ? CarbonImmutable::parse($at) : CarbonImmutable::now();
    }

    private function resolveCanonicalProgramId(?AttributionConversionRecord $attribution, mixed $linkId, mixed $programId, string $affiliateId, int $connectionIdentity): ?string
    {
        $suppliedProgramId = is_string($programId) && $programId !== '' ? $programId : null;

        if ($attribution !== null) {
            return $attribution->affiliateProgramId;
        }

        if (is_string($linkId) && $linkId !== '') {
            $link = app(TrackingLinkReader::class)->lockProgramReference($linkId, $connectionIdentity);

            if ($link === null || $link->affiliateId !== $affiliateId) {
                throw new InvalidArgumentException('The outcome link does not belong to its affiliate.');
            }

            if ($link->deactivatedAt !== null) {
                throw new InvalidArgumentException('The outcome link is inactive.');
            }

            if ($link->programId !== null && $suppliedProgramId !== null && $link->programId !== $suppliedProgramId) {
                throw new InvalidArgumentException('Outcome program must match the persisted tracking link.');
            }

            return $link->programId ?? $suppliedProgramId;
        }

        return $suppliedProgramId;
    }

    private function matchingLinkId(?string $linkId, ?string $programId, string $affiliateId, int $connectionIdentity): ?string
    {
        if ($linkId === null || $linkId === '' || $programId === null || $programId === '') {
            return null;
        }

        $reference = app(TrackingLinkReader::class)->lockProgramReference($linkId, $connectionIdentity);

        if ($reference === null || $reference->affiliateId !== $affiliateId || $reference->deactivatedAt !== null) {
            throw new InvalidArgumentException('Persisted attribution link is unavailable for this affiliate.');
        }

        return $reference->programId === $programId ? $linkId : null;
    }

    private function inheritedMatchingLinkId(?string $linkId, ?string $programId, string $affiliateId, int $connectionIdentity): ?string
    {
        if ($linkId === null || $linkId === '' || $programId === null || $programId === '') {
            return null;
        }

        $reference = app(TrackingLinkReader::class)->lockProgramReference($linkId, $connectionIdentity);

        if ($reference === null || $reference->affiliateId !== $affiliateId || $reference->programId !== $programId) {
            throw new InvalidArgumentException('Persisted attribution link is unavailable for this affiliate.');
        }

        if ($reference->participationGrantId !== null) {
            throw new InvalidArgumentException('Inherited outcome source uses a delegated link.');
        }

        return $reference->deactivatedAt === null ? $linkId : null;
    }

    /**
     * @param  array{id: string, business_key: string, affiliate_id: string, attribution_id: string, occurred_at: CarbonImmutable}  $expected
     * @return array{source: AffiliateConversion, business_key: string, occurred_at: CarbonImmutable}
     */
    private function lockInheritedSource(array $expected): array
    {
        $source = AffiliateConversion::query()
            ->where('idempotency_key', hash('sha256', $expected['business_key']))
            ->lockForUpdate()
            ->first();

        $sourceOccurredAt = $source !== null && $source->occurred_at !== null
            ? CarbonImmutable::instance($source->occurred_at)
            : null;

        if ($source === null
            || (string) $source->getKey() !== $expected['id']
            || (string) $source->affiliate_id !== $expected['affiliate_id']
            || $source->affiliate_attribution_id === null
            || (string) $source->affiliate_attribution_id !== $expected['attribution_id']
            || $sourceOccurredAt === null
            || ! $sourceOccurredAt->equalTo($expected['occurred_at'])) {
            throw new InvalidArgumentException('Inherited outcome source changed during outcome recording.');
        }

        return [
            'source' => $source,
            'business_key' => $expected['business_key'],
            'occurred_at' => $sourceOccurredAt,
        ];
    }

    private function assertReplayMatchesPosting(AffiliateConversion $existing, ?AffiliateConversion $source, ?string $sourceBusinessKey): void
    {
        $metadata = is_array($existing->metadata) ? $existing->metadata : [];
        $hasInheritedSource = array_key_exists('inherited_source_conversion_id', $metadata)
            || array_key_exists('inherited_source_business_key', $metadata);

        if ($source === null || $sourceBusinessKey === null) {
            if ($hasInheritedSource) {
                throw new InvalidArgumentException('Inherited outcome cannot be replayed through direct posting.');
            }

            return;
        }

        if (! $hasInheritedSource
            || ($metadata['inherited_source_conversion_id'] ?? null) !== (string) $source->getKey()
            || ($metadata['inherited_source_business_key'] ?? null) !== $sourceBusinessKey
            || (string) $existing->affiliate_id !== (string) $source->affiliate_id
            || $existing->affiliate_attribution_id === null
            || (string) $existing->affiliate_attribution_id !== (string) $source->affiliate_attribution_id
            || $existing->affiliate_link_id !== $source->affiliate_link_id
            || $existing->affiliate_program_id !== $source->affiliate_program_id
            || $existing->owner_type !== $source->owner_type
            || (string) $existing->owner_id !== (string) $source->owner_id) {
            throw new InvalidArgumentException('Inherited outcome replay does not match the persisted source.');
        }
    }

    private function assertInheritedSource(AffiliateConversion $source, AttributionConversionRecord $attribution, ConversionBeneficiary $affiliate, int $connectionIdentity): CarbonImmutable
    {
        if ((string) $source->affiliate_attribution_id !== $attribution->id
            || (string) $source->affiliate_id !== $attribution->affiliateId
            || (string) $source->affiliate_id !== (string) $affiliate->reference->id) {
            throw new InvalidArgumentException('Inherited outcome source does not match the persisted attribution.');
        }

        if ($source->owner_type !== $affiliate->reference->ownerType
            || (string) $source->owner_id !== (string) $affiliate->reference->ownerId
            || $source->owner_type !== $attribution->ownerType
            || (string) $source->owner_id !== (string) $attribution->ownerId) {
            throw new InvalidArgumentException('Inherited outcome source is outside the affiliate owner scope.');
        }

        if ($source->parent_conversion_id !== null
            || $source->performance_bonus_key !== null
            || $source->posting_event_key !== null
            || $source->accepted_external_leg_id !== null
            || $source->participation_grant_id !== null
            || $source->program_policy_version_id !== null
            || $source->customer_assignment_id !== null
            || $source->verified_correction_key !== null
            || $source->source_scope !== null
            || $source->source_ref !== null
            || $source->channel === 'upline'
            || $source->origin === VerifiedServicePosting::SOURCE
            || in_array($source->conversion_type, ['adjustment', 'reversal'], true)
            || mb_strtolower((string) $source->conversion_type) === RecordAffiliateAward::CONVERSION_TYPE) {
            throw new InvalidArgumentException('Inherited outcome source must be a direct outcome.');
        }

        $sourceMetadata = is_array($source->metadata) ? $source->metadata : [];

        if (array_key_exists('inherited_source_conversion_id', $sourceMetadata)
            || array_key_exists('inherited_source_business_key', $sourceMetadata)) {
            throw new InvalidArgumentException('Inherited outcome source must be a direct outcome.');
        }

        if ($source->status->equals(RejectedConversion::class) || $source->status->equals(ReversedConversion::class)) {
            throw new InvalidArgumentException('Inherited outcome source is disqualified.');
        }

        if ($source->occurred_at === null) {
            throw new InvalidArgumentException('Inherited outcome source has no occurrence time.');
        }

        $sourceOccurredAt = CarbonImmutable::instance($source->occurred_at);

        if ($attribution->expiresAt !== null && $sourceOccurredAt->greaterThanOrEqualTo($attribution->expiresAt)) {
            throw new InvalidArgumentException('Inherited outcome source occurred after attribution expiry.');
        }

        $sourceLinkId = $source->affiliate_link_id !== null ? (string) $source->affiliate_link_id : null;
        $sourceProgramId = $source->affiliate_program_id !== null ? (string) $source->affiliate_program_id : null;

        if ($sourceLinkId !== $attribution->affiliateLinkId || $sourceProgramId !== $attribution->affiliateProgramId) {
            throw new InvalidArgumentException('Inherited outcome source does not match the persisted attribution.');
        }

        if ($sourceLinkId !== null) {
            $link = app(TrackingLinkReader::class)->lockProgramReference($sourceLinkId, $connectionIdentity);

            if ($link === null || $link->affiliateId !== (string) $affiliate->reference->id || $link->programId !== $sourceProgramId) {
                throw new InvalidArgumentException('Inherited outcome source link does not match the persisted source.');
            }

            if ($link->participationGrantId !== null) {
                throw new InvalidArgumentException('Inherited outcome source uses a delegated link.');
            }
        }

        $corrected = AffiliateConversion::query()
            ->where('parent_conversion_id', (string) $source->getKey())
            ->whereNotNull('verified_correction_key')
            ->lockForUpdate()
            ->exists()
            || AffiliateConversion::query()
                ->where('parent_conversion_id', (string) $source->getKey())
                ->where('conversion_type', 'reversal')
                ->lockForUpdate()
                ->exists();

        if ($corrected) {
            throw new InvalidArgumentException('Inherited outcome source is disqualified.');
        }

        if (AffiliateFraudSignal::query()
            ->where('conversion_id', (string) $source->getKey())
            ->where('status', FraudSignalStatus::Confirmed)
            ->lockForUpdate()
            ->exists()) {
            throw new InvalidArgumentException('Inherited outcome source is disqualified.');
        }

        return $sourceOccurredAt;
    }

    private function assertSameOwner(AttributionConversionRecord $attribution, ConversionBeneficiary $affiliate): void
    {
        if ($attribution->ownerType !== $affiliate->reference->ownerType
            || (string) $attribution->ownerId !== (string) $affiliate->reference->ownerId) {
            throw new LogicException('Affiliate outcome recording requires an attribution and affiliate with the same owner.');
        }
    }

    /**
     * Precedence: explicit provenance wins, then payload, then attribution-derived
     * defaults. Existing payload-over-attribution behavior is preserved.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $provenance
     */
    private function mergedValue(array $provenance, array $payload, ?AttributionConversionRecord $attribution, string $key): mixed
    {
        if (array_key_exists($key, $provenance) && $provenance[$key] !== null) {
            return $provenance[$key];
        }

        if (array_key_exists($key, $payload) && $payload[$key] !== null) {
            return $payload[$key];
        }

        return $attribution?->provenance($key);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $provenance
     */
    private function assertAttributionReferences(
        AttributionConversionRecord $attribution,
        ConversionBeneficiary $affiliate,
        array $payload,
        array $provenance = [],
    ): void {
        foreach (['affiliate_link_id', 'affiliate_program_id'] as $key) {
            $reference = $this->mergedValue($provenance, $payload, $attribution, $key);

            if ((! is_string($reference) && ! is_int($reference) && $reference !== null)
                || (string) $reference !== (string) $attribution->provenance($key)) {
                throw new InvalidArgumentException(sprintf('Outcome reference [%s] must match the persisted attribution.', $key));
            }
        }

        if ($attribution->affiliateLinkId !== null
            && ! app(TrackingLinkReader::class)->belongsTo($attribution->affiliateLinkId, (string) $affiliate->reference->id)) {
            throw new InvalidArgumentException('The attribution link does not belong to its affiliate.');
        }

        if ($attribution->affiliateProgramId !== null
            && ! app(ProgramReferenceReader::class)->existsForOwner(
                $attribution->affiliateProgramId,
                $affiliate->reference->ownerType,
                $affiliate->reference->ownerId,
                spl_object_id((new AffiliateConversion)->getConnection()),
                includeGlobal: true,
            )) {
            throw new InvalidArgumentException('The attribution program is outside the affiliate owner scope.');
        }
    }

    /**
     * Validate explicit references for attribution-free recording. Link and
     * program integrity is checked against the resolved affiliate: a link
     * must belong to it, a program must exist within its allowed owner
     * scope. Precedence never bypasses these checks.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $provenance
     */
    private function assertStandaloneReferences(ConversionBeneficiary $affiliate, array $payload, array $provenance): void
    {
        $linkId = $this->mergedValue($provenance, $payload, null, 'affiliate_link_id');
        $programId = $this->mergedValue($provenance, $payload, null, 'affiliate_program_id');

        if ($linkId !== null && (! is_string($linkId) || ! app(TrackingLinkReader::class)->belongsTo($linkId, (string) $affiliate->reference->id))) {
            throw new InvalidArgumentException('The outcome link does not belong to its affiliate.');
        }

        if ($programId !== null && (! is_string($programId) || ! app(ProgramReferenceReader::class)->existsForOwner(
            $programId,
            $affiliate->reference->ownerType,
            $affiliate->reference->ownerId,
            spl_object_id((new AffiliateConversion)->getConnection()),
            includeGlobal: true,
        ))) {
            throw new InvalidArgumentException('The outcome program is outside the affiliate owner scope.');
        }
    }

    private function assertSameConnection(): void
    {
        $connection = (new AffiliateConversion)->getConnection();

        if ((new AffiliateBalance)->getConnection() !== $connection) {
            throw new LogicException('Affiliate outcome recording requires one shared connection instance for atomicity.');
        }

        app(FraudSignalMaintenance::class)->assertConnection($connection->getName(), spl_object_id($connection));
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return (string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23505';
    }
}
