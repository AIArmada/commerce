<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Data\AffiliateConversionData;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Events\AffiliateConversionRecorded;
use AIArmada\Affiliates\Exceptions\ProgramPolicyAcceptanceRequired;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionReader;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionRecord;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionDistribution;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentReader;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentRecord;
use AIArmada\Affiliates\Features\Attribution\Api\TouchpointReader;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionCalculationResult;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionPricing;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Conversions\Api\BudgetCommitmentGuard;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationEvidence;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationQuery;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationReader;
use AIArmada\Affiliates\Features\Conversions\Api\PurchaseHistoryStatus;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversionLine;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\QualifiedConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\Support\ConversionCustomerLock;
use AIArmada\Affiliates\Features\Conversions\Support\ConversionPolicyGate;
use AIArmada\Affiliates\Features\Conversions\Support\MinorApportioner;
use AIArmada\Affiliates\Features\Conversions\Support\OrderLineBasisCalculator;
use AIArmada\Affiliates\Features\Fraud\Api\FraudApi;
use AIArmada\Affiliates\Features\Identity\Api\ConversionBeneficiary;
use AIArmada\Affiliates\Features\Identity\Api\ConversionBeneficiaryReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicySnapshot;
use AIArmada\Affiliates\Features\Programs\Api\TrackingProgramGuard;
use AIArmada\Affiliates\Features\Webhooks\Api\WebhookApi;
use AIArmada\Cart\Cart;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Support\Stringable;
use InvalidArgumentException;
use LogicException;

final readonly class RecordAffiliateConversion implements CartConversionRecording
{
    public function __construct(
        private CommissionPricing $commissionPricing,
        private CommissionRuleCalculation $ruleEngine,
        private Dispatcher $events,
        private WebhookApi $webhooks,
        private AttributionDistribution $attributionModel,
        private AllocateUplineCommissions $allocateUpline,
        private ApplyConversionAccounting $accounting,
        private FraudApi $fraud,
        private TouchpointReader $touchpoints,
        private AttributionConversionReader $attributions,
        private OrderLineBasisCalculator $lineBasis,
        private TrackingProgramGuard $programs,
    ) {}

    public function record(Cart $cart, array $payload = []): ?AffiliateConversionData
    {
        return (new AffiliateConversion)->getConnection()->transaction(fn (): ?AffiliateConversionData => $this->recordPosting($cart, $payload));
    }

    public function recordFrozen(Cart $cart, string $attributionId, array $payload = []): ?AffiliateConversionData
    {
        $connection = (new AffiliateConversion)->getConnection();

        return $connection->transaction(fn (): ?AffiliateConversionData => $this->recordPosting($cart, $payload, $attributionId));
    }

    public function attributionTouchFor(Cart $cart): ?CarbonImmutable
    {
        return $this->resolveAttribution($cart, [])?->lastReferredAt;
    }

    /**
     * Record against an attribution frozen before an external checkout handoff.
     *
     * The frozen attribution is authoritative even if its cookie window or
     * tracked link changes before payment confirmation. A frozen commercial
     * attribution is one affiliate decision, so touchpoint weights cannot
     * fan the conversion out to other affiliates.
     *
     * @param  array<string, mixed>  $payload
     */
    private function recordCommercialForFrozenAttribution(
        Cart $cart,
        AttributionConversionRecord $attribution,
        array $payload,
        string $eventKey,
        string $payloadHash,
    ): ?AffiliateConversionData {
        $affiliate = app(ConversionBeneficiaryReader::class)->find($attribution->affiliateId, $this->connectionIdentity(), includeGlobal: true);

        if ($affiliate === null || ! $affiliate->commercial) {
            throw new InvalidArgumentException('Frozen commission attribution must belong to a commercial-purpose affiliate.');
        }

        if (isset($payload['affiliate_id']) && (string) $payload['affiliate_id'] !== (string) $affiliate->reference->id) {
            throw new InvalidArgumentException('Frozen commission attribution does not match the requested affiliate.');
        }

        foreach ([
            'affiliate_code' => $attribution->affiliateCode,
            'affiliate_link_id' => $attribution->affiliateLinkId,
            'affiliate_program_id' => $attribution->affiliateProgramId,
        ] as $key => $frozenValue) {
            if (array_key_exists($key, $payload)
                && ($payload[$key] === null ? null : (string) $payload[$key]) !== ($frozenValue === null ? null : (string) $frozenValue)) {
                throw new InvalidArgumentException("Frozen commission attribution does not match requested [{$key}].");
            }
        }

        $payload['affiliate_attribution_id'] = (string) $attribution->id;

        return $this->recordConversion($cart, $payload, $eventKey, $payloadHash, $attribution);
    }

    /** @param array<string, mixed> $payload */
    public function recordForOrderPayload(array $payload = []): ?AffiliateConversionData
    {
        return (new AffiliateConversion)->getConnection()->transaction(fn (): ?AffiliateConversionData => $this->recordPosting(null, $payload));
    }

    /** @param array<string, mixed> $payload */
    private function recordPosting(?Cart $cart, array $payload, ?string $frozenAttributionId = null): ?AffiliateConversionData
    {
        $connection = (new AffiliateConversion)->getConnection();
        $scope = OwnerScopeConfigFactory::fromConfig('affiliates.owner');
        $owner = $scope->enabled ? OwnerContext::resolveConfigured($scope) : null;

        if ($scope->enabled) {
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
        }

        $ownerType = $owner?->getMorphClass();
        $ownerId = $owner === null ? null : (string) $owner->getKey();
        $explicit = $payload['idempotency_key'] ?? null;

        if ($explicit !== null && (! is_string($explicit) || mb_trim($explicit) === '' || mb_strlen($explicit) > 64)) {
            throw new InvalidArgumentException('Explicit conversion idempotency keys must be non-empty strings up to 64 characters.');
        }

        $customerType = $this->resolveCustomerIdentityPart($payload['customer_type'] ?? null);
        $customerId = $this->resolveCustomerIdentityPart($payload['customer_id'] ?? null);

        if ($customerType !== null && $customerId !== null) {
            ConversionCustomerLock::acquire($connection, $ownerType, $ownerId, $customerType, $customerId);
        }

        $subtotal = $this->resolveMinorAmount($payload['subtotal'] ?? null, fn () => $cart !== null ? $cart->subtotal()->getAmount() : 0);
        $total = $this->resolveMinorAmount($payload['total'] ?? null, fn () => $cart !== null ? $cart->total()->getAmount() : 0);
        $externalReference = $payload['external_reference'] ?? null;
        $metadata = $payload['metadata'] ?? [];
        $nativeOrderId = is_array($metadata) && ($metadata['native_order_commission'] ?? false) === true
            && is_string($metadata['order_id'] ?? null) ? $metadata['order_id'] : null;
        $frozen = $frozenAttributionId !== null && $cart !== null
            ? $this->attributions->frozen($frozenAttributionId, spl_object_id($connection))
            : null;
        $identity = match (true) {
            $frozen !== null && is_string($explicit) => ['frozen-explicit', $frozen->affiliateId, mb_trim($explicit)],
            is_string($explicit) => ['explicit', mb_trim($explicit)],
            $nativeOrderId !== null => ['native-order', $nativeOrderId, $this->normalizeConversionType($payload['conversion_type'] ?? null), $this->normalizeEventType($payload['event_type'] ?? null)],
            is_string($externalReference) && mb_trim($externalReference) !== '' => ['reference', $externalReference, $this->normalizeConversionType($payload['conversion_type'] ?? null), $this->normalizeEventType($payload['event_type'] ?? null)],
            default => ['cart', $cart?->getIdentifier(), $cart?->instance(), $subtotal, $total, $customerType, $customerId, $payload['channel'] ?? null, $this->normalizeConversionType($payload['conversion_type'] ?? null), $this->normalizeEventType($payload['event_type'] ?? null)],
        };

        $eventKey = hash('sha256', json_encode([$ownerType, $ownerId, $identity], JSON_THROW_ON_ERROR));
        ConversionCustomerLock::acquire($connection, $ownerType, $ownerId, 'posting-event', $eventKey);

        $fingerprint = $payload;
        $fingerprint['subtotal'] = $subtotal;
        $fingerprint['total'] = $total;

        if (isset($fingerprint['occurred_at'])) {
            $fingerprint['occurred_at'] = $this->resolveOccurredAt($payload)->utc()->format('Y-m-d\\TH:i:s.uP');
        }

        $payloadHash = hash('sha256', json_encode(self::canonicalPostingValue([$fingerprint, $frozenAttributionId]), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $recorded = AffiliateConversion::query()->forOwner(includeGlobal: true)
            ->where('posting_event_key', $eventKey)->orderBy('posting_allocation_index')->get();

        if ($recorded->isNotEmpty()) {
            foreach ($recorded as $index => $conversion) {
                if ($conversion->posting_payload_hash !== $payloadHash) {
                    throw new InvalidArgumentException('Commercial posting identity already has different recorded terms.');
                }

                if ($conversion->posting_allocation_count !== $recorded->count() || $conversion->posting_allocation_index !== $index) {
                    throw new LogicException('Incomplete conversion allocation requires reconciliation before replay.');
                }

                $data = $conversion->toData();
                $connection->afterCommit(function () use ($data): void {
                    if ($this->shouldDispatch('dispatch_conversion')) {
                        $this->events->dispatch(new AffiliateConversionRecorded($data));
                    }
                });
            }

            return $recorded->firstOrFail()->toData();
        }

        if ($frozen !== null) {
            return $this->recordCommercialForFrozenAttribution(
                $cart,
                $frozen,
                $payload,
                $eventKey,
                $payloadHash,
            );
        }

        return $this->recordConversion($cart, $payload, $eventKey, $payloadHash);
    }

    private static function canonicalPostingValue(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->format('Y-m-d\\TH:i:s.uP');
        }

        if (is_object($value)) {
            $value = json_decode(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, flags: JSON_THROW_ON_ERROR);
        }

        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map(self::canonicalPostingValue(...), $value);
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private function recordConversion(?Cart $cart, array $payload, string $eventKey, string $payloadHash, ?AttributionConversionRecord $frozenAttribution = null): ?AffiliateConversionData
    {
        $occurredAt = $this->resolveOccurredAt($payload);
        $conversionType = $this->normalizeConversionType($payload['conversion_type'] ?? null);
        $eventType = $this->normalizeEventType($payload['event_type'] ?? null);
        $customerType = $this->resolveCustomerIdentityPart($payload['customer_type'] ?? null);
        $customerId = $this->resolveCustomerIdentityPart($payload['customer_id'] ?? null);
        $hasCustomerIdentity = $customerType !== null && $customerId !== null;

        if (! $hasCustomerIdentity) {
            $customerType = null;
            $customerId = null;
        }

        $explicitAttributionId = $payload['affiliate_attribution_id'] ?? null;

        if ($frozenAttribution === null && $explicitAttributionId !== null && (! is_string($explicitAttributionId) || ! Str::isUuid($explicitAttributionId))) {
            throw new InvalidArgumentException('Invalid attribution identity.');
        }

        $explicitAttribution = $frozenAttribution === null && is_string($explicitAttributionId) && $explicitAttributionId !== '';

        if ($frozenAttribution !== null) {
            $attribution = $frozenAttribution;
        } elseif ($explicitAttribution) {
            $attribution = $this->attributions->forConversion($explicitAttributionId, spl_object_id((new AffiliateConversion)->getConnection()));

            if ($attribution === null) {
                return null;
            }

            if ($attribution->expiresAt !== null && $occurredAt->greaterThanOrEqualTo($attribution->expiresAt)) {
                return null;
            }
        } else {
            $attribution = $this->resolveAttribution($cart, $payload);
        }

        $affiliate = $this->resolveAffiliate($payload, $attribution);

        if ($affiliate === null && $frozenAttribution === null && ! isset($payload['affiliate_id']) && ! isset($payload['affiliate_code']) && $hasCustomerIdentity) {
            $programHint = $payload['affiliate_program_id'] ?? null;

            if ($attribution !== null && $attribution->affiliateProgramId !== null) {
                $programHint = $attribution->affiliateProgramId;
            }
            $assignmentRecord = app(CustomerAssignmentReader::class)->activeFor(
                $customerType,
                $customerId,
                is_string($programHint) ? $programHint : null,
                $occurredAt,
            );

            if ($assignmentRecord !== null) {
                $affiliate = $this->beneficiaryForAssignment($assignmentRecord);
            }
        }

        if (! $affiliate) {
            return null;
        }

        $subtotalMinor = $this->resolveMinorAmount($payload['subtotal'] ?? null, fn () => $cart !== null ? $cart->subtotal()->getAmount() : 0);
        $totalMinor = $this->resolveMinorAmount($payload['total'] ?? null, fn () => $cart !== null ? $cart->total()->getAmount() : 0);

        $programId = is_string($payload['affiliate_program_id'] ?? null) ? $payload['affiliate_program_id'] : null;

        if ($attribution !== null && $attribution->affiliateProgramId !== null) {
            $programId = $attribution->affiliateProgramId;
        }

        $policySnapshot = is_string($programId) && $programId !== ''
            ? app(ProgramPolicyReader::class)->effectiveAt($programId, $occurredAt)
            : null;

        $customerAssignment = null;

        if ($frozenAttribution === null && ! isset($payload['affiliate_id']) && ! isset($payload['affiliate_code']) && $hasCustomerIdentity) {
            $customerAssignment = app(CustomerAssignmentReader::class)->activeFor(
                $customerType,
                $customerId,
                is_string($programId) ? $programId : null,
                $occurredAt,
            );

            if ($customerAssignment !== null) {
                $assignedAffiliate = $this->beneficiaryForAssignment($customerAssignment);

                if ($assignedAffiliate !== null) {
                    $affiliate = $assignedAffiliate;
                } else {
                    $customerAssignment = null;
                }
            }
        }

        $payloadLines = isset($payload['lines']) && is_array($payload['lines'])
            ? array_values(array_filter($payload['lines'], static fn (mixed $line): bool => is_array($line)))
            : [];

        $maturityDays = $policySnapshot !== null && $policySnapshot->maturityDays !== null
            ? $policySnapshot->maturityDays
            : max(0, (int) config('affiliates.payouts.maturity_days', 30));

        $lineCalculation = $payloadLines !== []
            ? $this->lineBasis->calculate(
                $payloadLines,
                max(0, (int) ($payload['order_discount_minor'] ?? 0)),
                max(0, (int) ($payload['order_shipping_minor'] ?? 0)),
                $this->linePricingOptions($payload, $policySnapshot),
            )
            : null;
        $eligibleLineBasis = $lineCalculation['eligible_basis_minor'] ?? null;

        $status = config('affiliates.commissions.default_status', PendingConversion::value());
        $statusEnum = ConversionStatus::fromString($status);
        $autoApprove = config('affiliates.commissions.auto_approve', false);

        $weights = $frozenAttribution instanceof AttributionConversionRecord || $customerAssignment !== null
            ? [$affiliate->reference->id => 1.0]
            : $this->attributionModel->distribute(
                $attribution === null ? [] : $this->touchpoints->distributionTouches((string) $attribution->id),
            );

        if ($weights === []) {
            $weights = [$affiliate->reference->id => 1.0];
        }

        $externalReference = $payload['external_reference'] ?? null;
        $channel = $payload['channel'] ?? $attribution?->channel;
        $conversions = [];
        $firstConversion = null;

        $connection = (new AffiliateConversion)->getConnection();

        $explicitIdempotencyKey = $payload['idempotency_key'] ?? null;

        if ($explicitIdempotencyKey !== null
            && (! is_string($explicitIdempotencyKey)
                || mb_trim($explicitIdempotencyKey) === ''
                || mb_strlen($explicitIdempotencyKey) > 64)) {
            throw new InvalidArgumentException('Explicit conversion idempotency keys must be non-empty strings up to 64 characters.');
        }

        if ($customerId !== null) {
            ConversionCustomerLock::acquire($connection, $affiliate->reference->ownerType, $affiliate->reference->ownerId, $customerType, $customerId);
        }

        $ids = array_values(array_unique([$affiliate->reference->id, ...array_map('strval', array_keys($weights))]));
        $locked = app(ConversionBeneficiaryReader::class)->lock($ids, spl_object_id($connection), includeGlobal: true);
        $affiliate = $locked[$affiliate->reference->id];

        $canonicalLinkId = $attribution?->affiliateLinkId;
        $linkForEligibility = null;

        if ($frozenAttribution !== null) {
            $lockedFrozen = $this->attributions->lockFrozen($frozenAttribution->id, spl_object_id($connection));

            if ($lockedFrozen->affiliateId !== $frozenAttribution->affiliateId
                || $lockedFrozen->affiliateProgramId !== $frozenAttribution->affiliateProgramId
                || $lockedFrozen->affiliateLinkId !== $frozenAttribution->affiliateLinkId) {
                throw new InvalidArgumentException('Frozen commission attribution changed during recording.');
            }

            $attribution = $lockedFrozen;

            $linkForEligibility = is_string($programId) && $programId !== ''
                ? $this->matchingLinkId($lockedFrozen->affiliateLinkId, $programId, $affiliate->reference->id, spl_object_id($connection))
                : null;

            if ($linkForEligibility === false) {
                return null;
            }
        } elseif ($attribution !== null) {
            $lockedAttribution = $explicitAttribution
                ? $this->attributions->lockForConversionById($attribution->id, spl_object_id($connection))
                : $this->attributions->lockForConversion($attribution->id, spl_object_id($connection));

            if ($lockedAttribution === null) {
                return null;
            }

            if ($lockedAttribution->expiresAt !== null && $occurredAt->greaterThanOrEqualTo($lockedAttribution->expiresAt)) {
                return null;
            }

            if ($lockedAttribution->affiliateId !== $attribution->affiliateId
                || $lockedAttribution->affiliateProgramId !== $attribution->affiliateProgramId
                || $lockedAttribution->affiliateLinkId !== $attribution->affiliateLinkId
                || $lockedAttribution->ownerType !== $affiliate->reference->ownerType
                || $lockedAttribution->ownerId !== $affiliate->reference->ownerId) {
                return null;
            }

            $suppliedProgramId = is_string($payload['affiliate_program_id'] ?? null) && $payload['affiliate_program_id'] !== ''
                ? $payload['affiliate_program_id'] : null;

            if ($suppliedProgramId !== null && $suppliedProgramId !== $lockedAttribution->affiliateProgramId) {
                throw new InvalidArgumentException('Conversion program must match the persisted attribution.');
            }

            $suppliedLinkId = $payload['affiliate_link_id'] ?? null;

            if ($suppliedLinkId !== null && (string) $suppliedLinkId !== (string) $lockedAttribution->affiliateLinkId) {
                throw new InvalidArgumentException('Conversion link must match the persisted attribution.');
            }

            $attribution = $lockedAttribution;

            $linkForEligibility = is_string($programId) && $programId !== ''
                ? $this->matchingLinkId($lockedAttribution->affiliateLinkId, $programId, $affiliate->reference->id, spl_object_id($connection))
                : null;

            if ($linkForEligibility === false) {
                return null;
            }
        } elseif (array_key_exists('affiliate_link_id', $payload) && $payload['affiliate_link_id'] !== null) {
            $standaloneLinkId = $payload['affiliate_link_id'];

            if (! is_string($standaloneLinkId) || ! Str::isUuid($standaloneLinkId)) {
                throw new InvalidArgumentException('Invalid conversion link identity.');
            }

            $reference = app(TrackingLinkReader::class)->lockProgramReference($standaloneLinkId, spl_object_id($connection));

            if ($reference === null || $reference->affiliateId !== $affiliate->reference->id) {
                throw new InvalidArgumentException('Conversion link does not belong to its affiliate.');
            }

            if ($reference->deactivatedAt !== null) {
                throw new InvalidArgumentException('Conversion link is inactive.');
            }

            if ($reference->programId !== null) {
                if ($programId !== null && $programId !== '' && $programId !== $reference->programId) {
                    throw new InvalidArgumentException('Conversion program must match the persisted tracking link.');
                }

                $programId = $reference->programId;
                $policySnapshot = app(ProgramPolicyReader::class)->effectiveAt($programId, $occurredAt);
                $maturityDays = $policySnapshot !== null && $policySnapshot->maturityDays !== null
                    ? $policySnapshot->maturityDays
                    : max(0, (int) config('affiliates.payouts.maturity_days', 30));

                if ($payloadLines !== []) {
                    $lineCalculation = $this->lineBasis->calculate(
                        $payloadLines,
                        max(0, (int) ($payload['order_discount_minor'] ?? 0)),
                        max(0, (int) ($payload['order_shipping_minor'] ?? 0)),
                        $this->linePricingOptions($payload, $policySnapshot),
                    );
                    $eligibleLineBasis = $lineCalculation['eligible_basis_minor'];
                }
            }

            $canonicalLinkId = $standaloneLinkId;
            $linkForEligibility = $programId !== null && $programId !== '' && $reference->programId === $programId
                ? $standaloneLinkId : null;
        }

        if ($frozenAttribution === null && $customerAssignment === null && $attribution !== null) {
            $weights = $this->attributionModel->distribute(
                $this->touchpoints->distributionTouches((string) $attribution->id),
            );

            if ($weights === []) {
                $weights = [$affiliate->reference->id => 1.0];
            }

            if (array_diff(array_map('strval', array_keys($weights)), array_keys($locked)) !== []) {
                return null;
            }
        }

        $channel = $payload['channel'] ?? $attribution?->channel;

        if (is_string($programId) && $programId !== '') {
            $checkEligibility = function (string $beneficiaryKey, ?string $linkId) use ($connection, $locked, $occurredAt, $programId): void {
                $beneficiary = $locked[$beneficiaryKey] ?? null;
                $owner = OwnerContext::fromTypeAndId($beneficiary?->reference->ownerType, $beneficiary?->reference->ownerId);

                OwnerContext::withOwner($owner, function () use ($beneficiaryKey, $connection, $linkId, $occurredAt, $programId): void {
                    $this->programs->lockEligibleForTracking(
                        $beneficiaryKey,
                        $programId,
                        spl_object_id($connection),
                        $occurredAt,
                        $linkId,
                    );
                });
            };

            try {
                $checkEligibility($affiliate->reference->id, $linkForEligibility);
            } catch (AuthorizationException) {
                return null;
            }

            foreach ($weights as $beneficiaryId => $weight) {
                $beneficiaryKey = (string) $beneficiaryId;

                if ($beneficiaryKey === $affiliate->reference->id) {
                    continue;
                }

                try {
                    $checkEligibility($beneficiaryKey, null);
                } catch (AuthorizationException) {
                    if ((float) $weight > 0.0) {
                        return null;
                    }

                    unset($weights[$beneficiaryId]);
                }
            }
        }

        $pricingOwner = OwnerContext::fromTypeAndId($affiliate->reference->ownerType, $affiliate->reference->ownerId);

        [$pricingContext, $primaryResolved] = OwnerContext::withOwner($pricingOwner, function () use ($affiliate, $attribution, $conversionType, $customerId, $customerType, $eligibleLineBasis, $eventType, $lineCalculation, $occurredAt, $payload, $policySnapshot, $programId, $subtotalMinor, $totalMinor): array {
            $pricingContext = $this->buildPricingContext(
                $affiliate,
                $payload,
                $conversionType,
                $eventType,
                $customerType,
                $customerId,
                is_string($programId) ? $programId : null,
                $occurredAt,
            );
            $primaryResolved = $this->resolveCommission(
                $affiliate,
                $eligibleLineBasis ?? $subtotalMinor ?? $totalMinor ?? 0,
                $payload,
                $attribution,
                $policySnapshot,
                $lineCalculation,
                $pricingContext,
            );

            return [$pricingContext, $primaryResolved];
        });

        $weightKeys = array_map(static fn (mixed $key): string => (string) $key, array_keys($weights));
        $weightValues = array_map(static fn (mixed $weight): float => max(0.0, (float) $weight), array_values($weights));
        $exactCommissions = [];
        $exactRevenues = [];
        $commissionWeights = [];
        $weightIndices = array_flip($weightKeys);

        foreach ($weightKeys as $index => $weightKey) {
            $candidate = $locked[$weightKey] ?? null;
            $commissionWeight = $candidate !== null && $candidate->commercial ? $weightValues[$index] : 0.0;
            $commissionWeights[] = $commissionWeight;
            $exactCommissions[] = $primaryResolved['commission_minor'] * $commissionWeight;
            $exactRevenues[] = ($eligibleLineBasis ?? $totalMinor ?? 0) * $weightValues[$index];
        }

        $portionCommissionList = MinorApportioner::apportionWeightedTotals($exactCommissions);
        $portionRevenueList = MinorApportioner::apportionWeightedTotals($exactRevenues);
        $portionCommissionsByAffiliate = array_combine($weightKeys, $portionCommissionList) ?: [];
        $portionRevenuesByAffiliate = array_combine($weightKeys, $portionRevenueList) ?: [];

        $portionLinesByAffiliate = [];
        $portionBasisByAffiliate = [];

        if ($lineCalculation !== null) {
            $lineKeys = array_map(static fn (array $line): string => (string) $line['key'], $lineCalculation['lines']);
            $basisWeights = array_map(static fn (array $line): int => $line['is_eligible'] ? (int) $line['basis_minor'] : 0, $lineCalculation['lines']);
            $lineCommissions = $primaryResolved['line_commissions'];
            $commissionLineWeights = $lineCommissions === null
                ? $basisWeights
                : array_map(static fn (string $key): int => $lineCommissions[$key] ?? 0, $lineKeys);

            if (array_sum($commissionLineWeights) === 0 && array_sum($portionCommissionList) > 0) {
                foreach ($lineCalculation['lines'] as $index => $line) {
                    if ($line['is_eligible']) {
                        $commissionLineWeights[$index] = 1;

                        break;
                    }
                }

                if (array_sum($commissionLineWeights) === 0) {
                    throw new LogicException('A positive line commission requires an eligible order line.');
                }
            }

            $commissionMatrix = MinorApportioner::apportionMatrix($portionCommissionList, array_values($commissionLineWeights));
            $basisMatrix = MinorApportioner::apportionMatrix($portionRevenueList, $basisWeights);

            foreach ($weightKeys as $index => $weightKey) {
                $portionLinesByAffiliate[$weightKey] = array_combine($lineKeys, $commissionMatrix[$index]);
                $portionBasisByAffiliate[$weightKey] = array_combine($lineKeys, $basisMatrix[$index]);
            }
        }

        foreach ($weights as $affiliateId => $weight) {
            $weight = max(0, (float) $weight);
            $portionRevenue = $portionRevenuesByAffiliate[(string) $affiliateId] ?? 0;
            $beneficiary = $locked[(string) $affiliateId] ?? null;

            if ($beneficiary === null) {
                throw new LogicException('A locked conversion beneficiary is unavailable.');
            }

            $affiliateId = (string) $beneficiary->reference->id;
            $ownerType = $beneficiary->reference->ownerType;
            $ownerId = $beneficiary->reference->ownerId;

            $idempotencyKey = $frozenAttribution !== null && is_string($explicitIdempotencyKey)
                ? hash('sha256', implode('|', [
                    'affiliate-conversion',
                    $ownerType ?? 'global',
                    $ownerId ?? 'global',
                    $affiliateId,
                    mb_trim($explicitIdempotencyKey),
                ]))
                : hash('sha256', json_encode([$eventKey, $ownerType, $ownerId, $affiliateId], JSON_THROW_ON_ERROR));

            $owner = OwnerContext::fromTypeAndId($ownerType, $ownerId);

            $outcome = OwnerContext::withOwner($owner, function () use ($idempotencyKey, $affiliate, $subtotalMinor, $totalMinor, $payload, $attribution, $beneficiary, $weight, $affiliateId, $portionRevenue, $conversionType, $eventType, $externalReference, $channel, $autoApprove, $statusEnum, $explicitIdempotencyKey, $cart, $ownerType, $ownerId, $lineCalculation, $eligibleLineBasis, $policySnapshot, $occurredAt, $customerAssignment, $frozenAttribution, $maturityDays, $primaryResolved, $portionCommissionsByAffiliate, $portionLinesByAffiliate, $portionBasisByAffiliate, $commissionWeights, $weightValues, $weightIndices, $pricingContext, $customerType, $customerId, $programId, $eventKey, $payloadHash, $weightKeys, $canonicalLinkId): array {
                $existing = AffiliateConversion::query()->forOwner(includeGlobal: true)
                    ->where('idempotency_key', $idempotencyKey)->first();

                if ($existing instanceof AffiliateConversion) {
                    return ['existing' => $existing->toData()];
                }

                if ($policySnapshot !== null
                    && $policySnapshot->requiresAcceptance()
                    && $beneficiary->commercial
                    && ! app(ProgramPolicyReader::class)->hasAccepted($affiliateId, $policySnapshot->id, $occurredAt)) {
                    throw new ProgramPolicyAcceptanceRequired($policySnapshot->id, $affiliateId);
                }

                $resolved = $primaryResolved;
                $commissionMinor = $resolved['commission_minor'];
                $portionCommission = $portionCommissionsByAffiliate[$affiliateId] ?? 0;
                $portionLineCommissions = $portionLinesByAffiliate[$affiliateId] ?? [];
                $portionLineBasis = $portionBasisByAffiliate[$affiliateId] ?? [];

                $effectiveAutoApprove = $autoApprove
                    && ! ($policySnapshot !== null
                        && ($policySnapshot->qualificationEvent !== null || $maturityDays > 0));

                $conversionMetadata = $this->buildConversionMetadata(
                    $payload['metadata'] ?? [],
                    $weight,
                    $payload['subject_type'] ?? $attribution?->subjectType,
                    $payload['subject_title_snapshot'] ?? $attribution?->subjectTitleSnapshot,
                );

                $conversionAttributes = [
                    'affiliate_id' => $affiliateId,
                    'affiliate_code' => $beneficiary->code,
                    'affiliate_attribution_id' => $attribution?->id,
                    'affiliate_link_id' => (string) $beneficiary->reference->id === (string) $affiliate->reference->id ? $canonicalLinkId : null,
                    'affiliate_program_id' => $programId,
                    'program_policy_version_id' => $policySnapshot?->id,
                    'customer_assignment_id' => $customerAssignment?->id,
                    'customer_type' => $customerType,
                    'customer_id' => $customerId,
                    'budget_commitment_id' => null,
                    'budget_currency' => null,
                    'budget_rate' => null,
                    'budget_requested_minor' => 0,
                    'budget_requested_count' => 0,
                    'budget_reserved_minor' => 0,
                    'budget_reserved_count' => 0,
                    'budget_committed_minor' => 0,
                    'budget_committed_count' => 0,
                    'mature_at' => $policySnapshot !== null && $policySnapshot->qualificationEvent !== null
                        ? null
                        : $occurredAt->addDays($maturityDays),
                    'subject_type' => $payload['subject_type'] ?? $attribution?->subjectType,
                    'subject_key' => $payload['subject_key'] ?? $attribution->subjectKey ?? $cart?->getIdentifier(),
                    'subject_id' => $payload['subject_id'] ?? $attribution?->subjectId,
                    'subject_instance' => $payload['subject_instance'] ?? $attribution->subjectInstance ?? $cart?->instance(),
                    'subject_title_snapshot' => $payload['subject_title_snapshot'] ?? $attribution?->subjectTitleSnapshot,
                    'voucher_code' => $payload['voucher_code'] ?? $attribution?->voucherCode,
                    'commission_override' => $payload['commission_override'] ?? $attribution?->commissionOverride,
                    'upline_levels' => $payload['upline_levels'] ?? $attribution?->uplineLevels,
                    'external_reference' => $externalReference,
                    'conversion_type' => $conversionType,
                    'event_type' => $eventType,
                    'subtotal_minor' => $subtotalMinor ?? 0,
                    'value_minor' => $portionRevenue,
                    'commission_minor' => $portionCommission,
                    'commission_currency' => mb_strtoupper((string) ($payload['commission_currency'] ?? $affiliate->currency)),
                    'status' => $effectiveAutoApprove ? ApprovedConversion::class : $statusEnum::class,
                    'channel' => $channel,
                    'origin' => $payload['origin'] ?? $attribution?->origin,
                    'source_ref' => $payload['source_ref'] ?? null,
                    'sharer_user_id' => $payload['sharer_user_id'] ?? $attribution?->sharerUserId,
                    'actor_user_id' => $payload['actor_user_id'] ?? null,
                    'metadata' => $conversionMetadata,
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerId,
                    'occurred_at' => $occurredAt,
                    'approved_at' => $effectiveAutoApprove ? CarbonImmutable::now() : null,
                ];

                if ($policySnapshot !== null && ($statusEnum->equals(ApprovedConversion::class) || $statusEnum->equals(PaidConversion::class) || $effectiveAutoApprove)) {
                    $candidate = (new AffiliateConversion)->forceFill($conversionAttributes);

                    if (app(ConversionPolicyGate::class)->approvalBlockReason($candidate, CarbonImmutable::now()) !== null) {
                        $conversionAttributes['status'] = $policySnapshot->qualificationEvent !== null ? PendingConversion::class : QualifiedConversion::class;
                        $conversionAttributes['approved_at'] = null;
                    }
                }

                if (is_string($payload['campaign_key'] ?? null)) {
                    $conversionAttributes['metadata']['campaign_key'] = $payload['campaign_key'];
                }

                if (is_string($explicitIdempotencyKey)) {
                    $conversionAttributes['metadata']['caller_idempotency_key'] = mb_trim($explicitIdempotencyKey);
                }

                $conversionAttributes['idempotency_key'] = $idempotencyKey;
                $conversionAttributes['posting_event_key'] = $eventKey;
                $conversionAttributes['posting_payload_hash'] = $payloadHash;
                $conversionAttributes['posting_allocation_index'] = $weightIndices[$affiliateId];
                $conversionAttributes['posting_allocation_count'] = count($weightKeys);
                $conversion = $this->createIdempotent($conversionAttributes);

                if (! $conversion->wasRecentlyCreated) {
                    return ['existing' => $conversion->toData()];
                }

                if ($customerAssignment !== null
                    && ! app(CustomerAssignmentReader::class)->consume($customerAssignment->id, $occurredAt, is_string($programId) ? $programId : null)) {
                    throw new LogicException('Customer assignment [' . $customerAssignment->id . '] is no longer claimable at the conversion time.');
                }

                if ($lineCalculation !== null) {
                    $this->persistConversionLines($conversion, $lineCalculation, $portionLineCommissions, $portionLineBasis);
                }

                $budgetReservation = ['commitment_id' => null, 'committed_minor' => 0, 'committed_count' => 0, 'exhausted' => false, 'currency' => mb_strtoupper((string) ($payload['commission_currency'] ?? $affiliate->currency)), 'rate' => null, 'requested_minor' => 0, 'requested_count' => 0, 'shortfall_minor' => 0, 'shortfall_count' => 0];

                if ($beneficiary->commercial && $resolved['mode'] !== 'non_commercial' && $policySnapshot !== null && $policySnapshot->budgetTerms() !== []) {
                    $budgetReservation = app(BudgetCommitmentGuard::class)->commitForConversion(
                        $policySnapshot->programId,
                        $affiliateId,
                        is_string($payload['campaign_key'] ?? null) ? $payload['campaign_key'] : null,
                        mb_strtoupper((string) ($payload['commission_currency'] ?? $affiliate->currency)),
                        $portionCommission,
                        $occurredAt,
                        $policySnapshot->budgetTerms(),
                        $policySnapshot->id,
                        $policySnapshot->effectiveFrom,
                        $policySnapshot->versionNumber,
                    );

                    $budgetMetadata = $conversion->metadata ?? [];

                    if ($budgetReservation['exhausted']) {
                        $budgetMetadata['budget_exhausted'] = true;
                        $budgetMetadata['budget_currency'] = $budgetReservation['currency'];
                        $budgetMetadata['budget_requested_minor'] = $budgetReservation['requested_minor'];
                        $budgetMetadata['budget_requested_count'] = $budgetReservation['requested_count'];
                        $budgetMetadata['budget_committed_minor'] = $budgetReservation['committed_minor'];
                        $budgetMetadata['budget_committed_count'] = $budgetReservation['committed_count'];
                        $budgetMetadata['budget_shortfall_minor'] = $budgetReservation['shortfall_minor'];
                        $budgetMetadata['budget_shortfall_count'] = $budgetReservation['shortfall_count'];
                        $budgetMetadata['budget_uncovered_currency'] = $budgetReservation['currency'];
                        $budgetMetadata['budget_uncovered_minor'] = $budgetReservation['shortfall_minor'];
                        $budgetMetadata['budget_uncovered_count'] = $budgetReservation['shortfall_count'];
                    }

                    if ($budgetReservation['commitment_id'] !== null || $budgetReservation['exhausted']) {
                        $conversion->forceFill([
                            'budget_commitment_id' => $budgetReservation['commitment_id'],
                            'budget_currency' => $budgetReservation['currency'],
                            'budget_rate' => $budgetReservation['rate'],
                            'budget_requested_minor' => $budgetReservation['requested_minor'],
                            'budget_requested_count' => $budgetReservation['requested_count'],
                            'budget_reserved_minor' => $budgetReservation['committed_minor'],
                            'budget_reserved_count' => $budgetReservation['committed_count'],
                            'budget_committed_minor' => $budgetReservation['committed_minor'],
                            'budget_committed_count' => $budgetReservation['committed_count'],
                            'metadata' => $budgetMetadata,
                        ])->save();
                    }
                }

                if (! $this->fraud->analyzeConversion((string) $conversion->getKey())->allowed
                    && ! $conversion->update(['status' => RejectedConversion::class])) {
                    throw new LogicException('Affiliate conversion fraud rejection was cancelled.');
                }

                if ($conversion->status->equals(RejectedConversion::class)) {
                    app(BudgetCommitmentGuard::class)->releaseForConversion((string) $conversion->getKey());
                }

                $this->accounting->handle($conversion);

                app(RecordConversionDecision::class)->record($conversion, [
                    'conversion_type' => $conversionType,
                    'renewal_of' => $pricingContext['renewal_of'],
                    'pricing_context' => $pricingContext,
                    'external_reference' => $externalReference,
                    'occurred_at' => $occurredAt->toIso8601String(),
                    'attribution_reason' => $this->attributionReason($payload, $attribution, $frozenAttribution, $customerAssignment),
                    'attribution_id' => $attribution?->id,
                    'customer_assignment_id' => $customerAssignment?->id,
                    'policy_version' => $policySnapshot?->toArray(),
                    'basis_minor' => $eligibleLineBasis ?? $subtotalMinor ?? $totalMinor ?? 0,
                    'line_calculation' => $lineCalculation,
                    'mode' => $resolved['mode'],
                    'mode_params' => $resolved['mode_params'],
                    'calculation_metadata' => $resolved['calculation']?->metadata,
                    'applied_rules' => $resolved['mode_params']['applied_rules'] ?? $resolved['calculation']?->appliedRules,
                    'excluded_rules' => $lineCalculation === null ? [] : array_values(array_filter(array_map(
                        static fn (array $line): ?array => ($line['is_eligible'] ?? true) ? null : ['order_line_key' => $line['key'], 'reason' => $line['exclusion_reason']],
                        $lineCalculation['lines'],
                    ))),
                    'full_commission_minor' => $commissionMinor,
                    'portion_commission_minor' => $portionCommission,
                    'currency' => mb_strtoupper((string) ($payload['commission_currency'] ?? $affiliate->currency)),
                    'weight' => $weight,
                    'allocation_weights' => $commissionWeights,
                    'revenue_allocation_weights' => $weightValues,
                    'allocation_index' => $weightIndices[$affiliateId],
                    'fx_evidence' => [
                        'rate_to_base' => $conversion->commission_rate_to_base !== null ? (string) $conversion->commission_rate_to_base : null,
                        'rate_base' => $conversion->commission_rate_base,
                    ],
                    'maturity_evidence' => [
                        'mature_at' => ($policySnapshot !== null && $policySnapshot->qualificationEvent !== null)
                            ? null
                            : $occurredAt->addDays($maturityDays)->toIso8601String(),
                        'clock_start' => ($policySnapshot !== null && $policySnapshot->qualificationEvent !== null)
                            ? 'qualification'
                            : 'occurrence',
                        'maturity_days' => $maturityDays,
                        'qualification_event' => $policySnapshot?->qualificationEvent,
                    ],
                    'budget_evidence' => $budgetReservation,
                ]);

                return $conversion->status->equals(RejectedConversion::class)
                    ? ['rejected' => $conversion->toData()]
                    : ['created' => $conversion->toData()];
            });

            if (isset($outcome['existing'])) {
                $existingData = $outcome['existing'];
                $firstConversion ??= $existingData;

                $connection->afterCommit(function () use ($existingData): void {
                    if ($this->shouldDispatch('dispatch_conversion')) {
                        $this->events->dispatch(new AffiliateConversionRecorded($existingData));
                    }
                });

                continue;
            }

            if (isset($outcome['rejected'])) {
                $firstConversion ??= $outcome['rejected'];

                continue;
            }

            /** @var AffiliateConversionData $conversionData */
            $conversionData = $outcome['created'];
            $firstConversion ??= $conversionData;
            $conversions[] = $conversionData;

            $connection->afterCommit(function () use ($conversionData): void {
                if ($this->shouldDispatch('dispatch_conversion')) {
                    $this->events->dispatch(new AffiliateConversionRecorded($conversionData));
                }

                if ($this->shouldDispatch('dispatch_webhooks')) {
                    $this->webhooks->dispatch('conversion', $conversionData->toArray());
                }
            });
        }

        if ($conversions !== []) {
            $this->allocateUpline->handle(
                $conversions,
                $autoApprove && ! ($policySnapshot !== null
                    && ($policySnapshot->qualificationEvent !== null || $maturityDays > 0)),
                $statusEnum,
                $attribution?->id,
            );
        }

        return $firstConversion;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createIdempotent(array $attributes): AffiliateConversion
    {
        $existing = AffiliateConversion::query()->forOwner(includeGlobal: true)
            ->where('idempotency_key', $attributes['idempotency_key'])
            ->first();

        if ($existing) {
            $existing->wasRecentlyCreated = false;

            return $existing;
        }

        try {
            $conversion = (new AffiliateConversion)->getConnection()->transaction(function () use ($attributes): AffiliateConversion {
                $model = new AffiliateConversion(Arr::except($attributes, ['owner_type', 'owner_id', 'posting_event_key', 'posting_payload_hash', 'posting_allocation_index', 'posting_allocation_count']));
                $model->forceFill(Arr::only($attributes, ['owner_type', 'owner_id', 'posting_event_key', 'posting_payload_hash', 'posting_allocation_index', 'posting_allocation_count']));
                if (! $model->save()) {
                    throw new LogicException('Affiliate conversion creation was cancelled.');
                }

                return $model;
            }, attempts: 1);
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            $existing = AffiliateConversion::query()->forOwner(includeGlobal: true)
                ->where('idempotency_key', $attributes['idempotency_key'])
                ->firstOrFail();
            $existing->wasRecentlyCreated = false;

            return $existing;
        }

        $conversion->wasRecentlyCreated = true;

        return $conversion;
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return (string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23505';
    }

    /**
     * @param  array{lines: list<array<string, mixed>>, total_basis_minor: int, eligible_basis_minor: int}  $lineCalculation
     * @param  array<string, int>  $portionLineCommissions
     * @param  array<string, int>  $portionLineBasis
     */
    private function persistConversionLines(AffiliateConversion $conversion, array $lineCalculation, array $portionLineCommissions, array $portionLineBasis): void
    {
        foreach ($lineCalculation['lines'] as $line) {
            (new AffiliateConversionLine)->forceFill([
                'conversion_id' => (string) $conversion->getKey(),
                'order_line_key' => (string) $line['key'],
                'sku' => $line['sku'],
                'purchasable_type' => $line['purchasable_type'],
                'purchasable_id' => $line['purchasable_id'],
                'category' => $line['category'],
                'quantity' => (int) $line['quantity'],
                'unit_price_minor' => (int) $line['unit_price_minor'],
                'discount_minor' => (int) $line['discount_minor'],
                'tax_minor' => (int) $line['tax_minor'],
                'shipping_minor' => (int) $line['shipping_minor'],
                'basis_minor' => $portionLineBasis[(string) $line['key']] ?? 0,
                'commission_minor' => $portionLineCommissions[(string) $line['key']] ?? 0,
                'is_eligible' => (bool) $line['is_eligible'],
                'exclusion_reason' => $line['exclusion_reason'],
                'net_revenue_minor' => $line['net_revenue_minor'],
                'margin_minor' => $line['margin_minor'],
            ])->save();
        }
    }

    private function matchingLinkId(?string $linkId, ?string $programId, string $affiliateId, int $connectionIdentity): string | false | null
    {
        if ($linkId === null || $linkId === '' || $programId === null || $programId === '') {
            return null;
        }

        $reference = app(TrackingLinkReader::class)->lockProgramReference($linkId, $connectionIdentity);

        if ($reference === null || $reference->affiliateId !== $affiliateId || $reference->deactivatedAt !== null) {
            return false;
        }

        return $reference->programId === $programId ? $linkId : null;
    }

    /** @param array<string, mixed> $payload */
    private function attributionReason(array $payload, ?AttributionConversionRecord $attribution, ?AttributionConversionRecord $frozenAttribution, ?CustomerAssignmentRecord $customerAssignment): string
    {
        if ($customerAssignment !== null) {
            return 'customer_assignment';
        }

        if ($frozenAttribution !== null) {
            return 'frozen_attribution';
        }

        if (isset($payload['affiliate_id'])) {
            return 'explicit_affiliate';
        }

        if (isset($payload['affiliate_code'])) {
            return 'explicit_code';
        }

        return $attribution !== null ? 'cart_attribution' : 'none';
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

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function linePricingOptions(array $payload, ?ProgramPolicySnapshot $policySnapshot): array
    {
        $configured = config('affiliates.commissions.line_pricing', []);
        $configured = is_array($configured) ? $configured : [];

        if ($policySnapshot !== null) {
            return array_merge($configured, $policySnapshot->linePricingOptions());
        }

        $fromPayload = is_array($payload['line_pricing'] ?? null) ? $payload['line_pricing'] : [];

        return array_merge($configured, $fromPayload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{lines: list<array<string, mixed>>, total_basis_minor: int, eligible_basis_minor: int}|null  $lineCalculation
     * @param  array<string, mixed>  $pricingContext
     * @return array{commission_minor: int, calculation: CommissionCalculationResult|null, mode: string, mode_params: array<string, mixed>, line_commissions: array<string, int>|null}
     */
    private function resolveCommission(
        ConversionBeneficiary $affiliate,
        int $baseAmount,
        array $payload,
        ?AttributionConversionRecord $attribution,
        ?ProgramPolicySnapshot $policySnapshot = null,
        ?array $lineCalculation = null,
        array $pricingContext = [],
    ): array {
        if (! $affiliate->commercial) {
            return ['commission_minor' => 0, 'calculation' => null, 'mode' => 'non_commercial', 'mode_params' => [], 'line_commissions' => null];
        }

        if (isset($payload['commission'])) {
            $commission = $this->commissionPricing->clamp($this->resolveMinorAmount($payload['commission'], fn () => 0) ?? 0);

            return ['commission_minor' => $commission, 'calculation' => null, 'mode' => 'explicit', 'mode_params' => ['commission_minor' => $commission, 'base_amount_minor' => $baseAmount, ...$this->clampBounds()], 'line_commissions' => null];
        }

        $voucherOverride = $payload['commission_override'] ?? $attribution?->commissionOverride;

        if (is_array($voucherOverride) && isset($voucherOverride['type'], $voucherOverride['value'])) {
            $commission = $this->commissionPricing->clamp($this->calculateVoucherCommission($voucherOverride, $baseAmount));

            return [
                'commission_minor' => $commission,
                'calculation' => null,
                'mode' => 'voucher_override',
                'mode_params' => ['type' => (string) $voucherOverride['type'], 'value' => (int) $voucherOverride['value'], 'base_amount_minor' => $baseAmount, 'percentage_scale' => max(1, (int) config('affiliates.currency.percentage_scale', 100)), ...$this->clampBounds()],
                'line_commissions' => null,
            ];
        }

        $programId = is_string($payload['affiliate_program_id'] ?? null) ? $payload['affiliate_program_id'] : null;

        if ($attribution !== null && $attribution->affiliateProgramId !== null) {
            $programId = $attribution->affiliateProgramId;
        }

        if ($programId) {
            $at = $payload['occurred_at'] ?? null;
            $occurredAt = $at instanceof DateTimeInterface
                ? CarbonImmutable::instance($at)
                : (is_string($at) ? CarbonImmutable::parse($at) : CarbonImmutable::now());

            $context = array_merge($pricingContext, ['program_id' => $programId]);

            if ($policySnapshot !== null) {
                $context['policy_version_id'] = $policySnapshot->id;
            }

            if ($lineCalculation !== null) {
                return $this->resolveLineCommissions($affiliate, $context, $lineCalculation, $occurredAt);
            }

            $result = $this->ruleEngine->calculate((string) $affiliate->reference->id, $baseAmount, $context, $occurredAt);

            return ['commission_minor' => $result->finalCommissionMinor, 'calculation' => $result, 'mode' => 'schedule', 'mode_params' => ['schedule' => $result->metadata['schedule'] ?? null, 'base_amount_minor' => $baseAmount], 'line_commissions' => null];
        }

        $commission = $this->commissionPricing->calculateBase($affiliate->commissionType, $affiliate->commissionRate, $baseAmount);

        return [
            'commission_minor' => $commission,
            'calculation' => null,
            'mode' => 'affiliate_default',
            'mode_params' => ['type' => $affiliate->commissionType, 'value' => $affiliate->commissionRate, 'base_amount_minor' => $baseAmount, 'percentage_scale' => max(1, (int) config('affiliates.currency.percentage_scale', 100)), ...$this->clampBounds()],
            'line_commissions' => null,
        ];
    }

    /**
     * Price each eligible line with its own authoritative rule context.
     *
     * @param  array<string, mixed>  $context
     * @param  array{lines: list<array<string, mixed>>, total_basis_minor: int, eligible_basis_minor: int}  $lineCalculation
     * @return array{commission_minor: int, calculation: CommissionCalculationResult|null, mode: string, mode_params: array<string, mixed>, line_commissions: array<string, int>|null}
     */
    private function resolveLineCommissions(ConversionBeneficiary $affiliate, array $context, array $lineCalculation, CarbonImmutable $occurredAt): array
    {
        $engineLines = [];
        $keys = [];

        foreach ($lineCalculation['lines'] as $line) {
            $key = (string) $line['key'];
            $keys[] = $key;
            if (! $line['is_eligible']) {
                continue;
            }

            $basis = (int) $line['basis_minor'];

            $engineLines[] = [
                'key' => $key,
                'basis_minor' => $basis,
                'context' => [
                    'sku' => $line['sku'] ?? null,
                    'purchasable_type' => $line['purchasable_type'] ?? null,
                    'purchasable_id' => $line['purchasable_id'] ?? null,
                    'category' => $line['category'] ?? null,
                ],
            ];
        }

        if ($engineLines === []) {
            return ['commission_minor' => 0, 'calculation' => null, 'mode' => 'non_commercial', 'mode_params' => [], 'line_commissions' => null];
        }

        $components = $this->ruleEngine->calculateLineComponents(
            (string) $affiliate->reference->id,
            $engineLines,
            $context,
            $occurredAt,
        );

        $basesByKey = [];
        $lineEvidenceByKey = [];

        foreach ($components->lines as $component) {
            $basesByKey[(string) $component['key']] = (int) ($component['base_minor'] ?? 0) + (int) ($component['volume_minor'] ?? 0);
            $lineEvidenceByKey[(string) $component['key']] = $component;
        }

        $basisWeights = array_map(
            static fn (array $line): float => (float) ((bool) ($line['is_eligible'] ?? false) ? (int) ($line['basis_minor'] ?? 0) : 0),
            $lineCalculation['lines'],
        );
        $totalBasisWeight = array_sum($basisWeights);
        $promotionShares = $components->promotionTotalMinor === 0
            ? array_fill(0, count($keys), 0)
            : MinorApportioner::apportionWeightedTotals(array_map(
                static fn (float $weight): float => $totalBasisWeight > 0.0 ? $components->promotionTotalMinor * $weight / $totalBasisWeight : 0.0,
                $basisWeights,
            ));

        $subtotals = [];

        foreach ($keys as $index => $key) {
            $subtotals[$key] = ($basesByKey[$key] ?? 0) + (int) ($promotionShares[$index] ?? 0);
        }

        $subtotalSum = array_sum($subtotals);
        $fullCommission = $components->finalTotalMinor;

        if ($subtotalSum !== $fullCommission) {
            if ($subtotalSum > 0) {
                $exact = array_map(
                    static fn (string $key): float => $fullCommission * $subtotals[$key] / $subtotalSum,
                    $keys,
                );
                $allocated = MinorApportioner::apportionWeightedTotals($exact);
            } else {
                $allocated = array_fill(0, count($keys), 0);
                $largestIndex = 0;
                $largestBasis = -1;

                foreach ($lineCalculation['lines'] as $index => $line) {
                    if (! $line['is_eligible']) {
                        continue;
                    }

                    $basis = (int) $line['basis_minor'];

                    if ($basis > $largestBasis) {
                        $largestBasis = $basis;
                        $largestIndex = $index;
                    }
                }

                $allocated[$largestIndex] = $fullCommission;
            }

            foreach ($keys as $index => $key) {
                $subtotals[$key] = (int) ($allocated[$index] ?? 0);
            }
        }

        $lineEvidence = [];

        foreach ($keys as $index => $key) {
            $component = $lineEvidenceByKey[$key] ?? [];
            $lineEvidence[] = [
                'key' => $key,
                'basis_minor' => (int) ($component['basis_minor'] ?? 0),
                'base_minor' => (int) ($component['base_minor'] ?? 0),
                'volume_minor' => (int) ($component['volume_minor'] ?? 0),
                'promotion_minor' => (int) ($promotionShares[$index] ?? 0),
                'commission_minor' => $subtotals[$key],
                'rule_id' => $component['rule_id'] ?? null,
                'commission_type' => $component['commission_type'] ?? null,
                'commission_value' => $component['commission_value'] ?? null,
                'schedule' => $components->metadata,
            ];
        }

        $lineCommissions = [];

        foreach ($keys as $key) {
            $lineCommissions[$key] = $subtotals[$key];
        }

        return [
            'commission_minor' => $fullCommission,
            'calculation' => null,
            'mode' => 'schedule_lines',
            'mode_params' => [
                'lines' => $lineEvidence,
                'applied_rules' => $components->appliedRules,
                'promotion_total_minor' => $components->promotionTotalMinor,
                'final_total_minor' => $components->finalTotalMinor,
                'schedule_metadata' => $components->metadata,
            ],
            'line_commissions' => $lineCommissions,
        ];
    }

    /** @return array{minimum_minor: int, maximum_minor: int|null} */
    private function clampBounds(): array
    {
        $maximum = config('affiliates.commissions.maximum_minor');

        return [
            'minimum_minor' => max(0, (int) config('affiliates.commissions.minimum_minor', 0)),
            'maximum_minor' => $maximum === null ? null : (int) $maximum,
        ];
    }

    /** @param array{type: mixed, value: mixed} $override */
    private function calculateVoucherCommission(array $override, int $baseAmount): int
    {
        $type = $override['type'];
        $value = (int) $override['value'];

        if ($type === CommissionType::Fixed->value) {
            return max(0, $value);
        }

        $scale = max(1, (int) config('affiliates.currency.percentage_scale', 100));

        return (int) max(0, round(($baseAmount * $value) / ($scale * 100)));
    }

    /** @param array<string, mixed> $payload */
    private function resolveAttribution(?Cart $cart, array $payload): ?AttributionConversionRecord
    {
        $attributionId = $payload['affiliate_attribution_id'] ?? null;

        if ($attributionId !== null && ! is_string($attributionId)) {
            throw new InvalidArgumentException('Invalid attribution identity.');
        }

        $cartIdentifier = $cart?->getIdentifier();

        if ($attributionId === null && ($cartIdentifier === null || $cartIdentifier === '')) {
            return null;
        }

        return $this->attributions->active(
            $attributionId,
            $cartIdentifier,
            $cart?->instance() ?? 'default',
            spl_object_id((new AffiliateConversion)->getConnection()),
        );
    }

    /** @param array<string, mixed> $payload */
    private function resolveAffiliate(array $payload, ?AttributionConversionRecord $attribution): ?ConversionBeneficiary
    {
        $reader = app(ConversionBeneficiaryReader::class);
        $connectionIdentity = $this->connectionIdentity();

        if (isset($payload['affiliate_id'])) {
            if (! is_string($payload['affiliate_id'])) {
                throw new InvalidArgumentException('Invalid conversion affiliate identity.');
            }

            return $reader->find($payload['affiliate_id'], $connectionIdentity, includeGlobal: true);
        }

        if (isset($payload['affiliate_code'])) {
            if (! is_string($payload['affiliate_code'])) {
                throw new InvalidArgumentException('Invalid conversion affiliate code.');
            }

            return $reader->findByCode($payload['affiliate_code'], $connectionIdentity);
        }

        return $attribution === null ? null : $reader->find($attribution->affiliateId, $connectionIdentity, includeGlobal: true);
    }

    private function beneficiaryForAssignment(CustomerAssignmentRecord $assignment): ?ConversionBeneficiary
    {
        $beneficiary = app(ConversionBeneficiaryReader::class)->find(
            $assignment->affiliateId,
            $this->connectionIdentity(),
            includeGlobal: true,
        );

        if ($beneficiary === null
            || ! $this->sameOwner(
                $assignment->ownerType,
                $assignment->ownerId,
                $beneficiary->reference->ownerType,
                $beneficiary->reference->ownerId,
            )) {
            return null;
        }

        return $beneficiary;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function buildPricingContext(
        ConversionBeneficiary $affiliate,
        array $payload,
        string $conversionType,
        string $eventType,
        ?string $customerType,
        ?string $customerId,
        ?string $programId,
        CarbonImmutable $occurredAt,
    ): array {
        $ownerType = $affiliate->reference->ownerType;
        $ownerId = $affiliate->reference->ownerId;
        $eventTypeLower = mb_strtolower($eventType);
        $customerIdentified = $customerType !== null && $customerId !== null;
        $claimedRenewalOf = $this->payloadString($payload, 'renewal_of');
        $claimedSubscriptionReference = $this->payloadString($payload, 'subscription_reference')
            ?? $this->payloadString($payload, 'subscription_id');
        $renewalClaimed = $claimedRenewalOf !== null
            || $claimedSubscriptionReference !== null
            || in_array($conversionType, ['renewal', 'recurring', 'subscription_renewal'], true)
            || in_array($eventTypeLower, ['renewal', 'recurring', 'subscription_renewal'], true);
        $purchaseEvent = in_array($conversionType, ['purchase', 'renewal', 'recurring', 'subscription_renewal'], true)
            || $eventTypeLower === 'purchase';
        $providedEvidence = $this->payloadClassificationEvidence($payload);
        $resolvedEvidence = null;
        $query = null;

        if ($customerIdentified) {
            ConversionCustomerLock::acquire(
                (new AffiliateConversion)->getConnection(),
                $ownerType,
                $ownerId,
                $customerType,
                $customerId,
            );

            $query = new ConversionClassificationQuery(
                ownerType: $ownerType,
                ownerId: $ownerId,
                customerType: $customerType,
                customerId: $customerId,
                occurredAt: $occurredAt,
                conversionType: $conversionType,
                eventType: $eventType,
                eventReference: $this->payloadString($payload, 'external_reference'),
                sourceEventId: $this->payloadString($payload, 'event_id')
                    ?? (is_array($payload['metadata'] ?? null) ? $this->payloadString($payload['metadata'], 'order_id') : null),
                programId: $programId !== null && $programId !== '' ? $programId : null,
                claimedRenewalOf: $claimedRenewalOf,
                claimedSubscriptionReference: $claimedSubscriptionReference,
            );

            if ($providedEvidence === null || ($renewalClaimed && $providedEvidence->renewal === null)) {
                $resolvedEvidence = $this->resolveClassificationEvidence($query);
            }

            if ($providedEvidence === null) {
                $providedEvidence = $resolvedEvidence;
            }
        }

        $renewalRecord = $providedEvidence?->renewal;
        $renewalSource = $providedEvidence?->source;
        $renewalEvidenceReference = $renewalRecord !== null
            ? ($renewalRecord->evidenceReference ?? $providedEvidence->evidenceReference)
            : $providedEvidence?->evidenceReference;

        if ($renewalRecord === null && $resolvedEvidence?->renewal !== null) {
            $renewalRecord = $resolvedEvidence->renewal;
            $renewalSource = $resolvedEvidence->source;
            $renewalEvidenceReference = $renewalRecord->evidenceReference ?? $resolvedEvidence->evidenceReference;
        }

        $renewalClaimed = $renewalClaimed || $renewalRecord !== null;
        $verifiedRenewal = null;

        if ($renewalClaimed
            && $renewalRecord !== null
            && ($claimedRenewalOf === null || $renewalRecord->renewalOf === $claimedRenewalOf)
            && ($claimedSubscriptionReference === null || $renewalRecord->subscriptionReference === $claimedSubscriptionReference)) {
            $verifiedRenewal = $renewalRecord;
        }

        $isFirstPurchase = null;
        $isRepeatPurchase = null;
        $isRenewal = null;
        $isRecurring = null;
        $classification = 'unknown';

        if ($renewalClaimed) {
            if ($verifiedRenewal !== null) {
                $isFirstPurchase = false;
                $isRepeatPurchase = false;
                $isRenewal = true;
                $isRecurring = true;
                $classification = 'renewal';
            }
        } elseif ($purchaseEvent) {
            $purchaseHistory = $customerIdentified && $providedEvidence !== null
                ? $providedEvidence->purchaseHistory
                : PurchaseHistoryStatus::Unknown;

            if ($purchaseHistory === PurchaseHistoryStatus::First) {
                $isFirstPurchase = true;
                $isRepeatPurchase = false;
                $isRenewal = false;
                $isRecurring = false;
                $classification = 'first';
            } elseif ($purchaseHistory === PurchaseHistoryStatus::Repeat) {
                $isFirstPurchase = false;
                $isRepeatPurchase = true;
                $isRenewal = false;
                $isRecurring = true;
                $classification = 'repeat';
            }
        } else {
            $isRenewal = false;
            $isRecurring = false;
            $classification = 'other';
        }

        $affiliateFirst = null;
        $affiliateRepeat = null;
        $affiliateClassification = 'unknown';

        if ($customerIdentified) {
            $hasPriorAffiliatePurchase = $this->priorAffiliatePurchaseQuery(
                $ownerType,
                $ownerId,
                $customerType,
                $customerId,
                $programId,
            )
                ->where(function (Builder $query) use ($occurredAt): void {
                    $query->whereNull('occurred_at')->orWhere('occurred_at', '<=', $occurredAt);
                })
                ->exists();
            $affiliateFirst = ! $hasPriorAffiliatePurchase;
            $affiliateRepeat = $hasPriorAffiliatePurchase;
            $affiliateClassification = $hasPriorAffiliatePurchase ? 'repeat' : 'first';
        }

        return [
            'conversion_type' => $conversionType,
            'event_type' => $eventType,
            'is_first_purchase' => $isFirstPurchase,
            'is_repeat_purchase' => $isRepeatPurchase,
            'is_renewal' => $isRenewal,
            'is_recurring' => $isRecurring,
            'first_purchase' => $isFirstPurchase,
            'repeat_purchase' => $isRepeatPurchase,
            'renewal' => $isRenewal,
            'recurring' => $isRecurring,
            'is_first' => $isFirstPurchase,
            'is_repeat' => $isRepeatPurchase,
            'purchase_classification' => $classification,
            'purchase_type' => $classification,
            'renewal_of' => $verifiedRenewal?->renewalOf,
            'renewal_subscription_reference' => $verifiedRenewal?->subscriptionReference,
            'renewal_evidence_reference' => $verifiedRenewal !== null ? $renewalEvidenceReference : null,
            'renewal_evidence_source' => $verifiedRenewal !== null ? $renewalSource : null,
            'claimed_renewal_of' => $claimedRenewalOf,
            'claimed_subscription_reference' => $claimedSubscriptionReference,
            'classification_source' => $customerIdentified ? $providedEvidence?->source : null,
            'classification_evidence_reference' => $customerIdentified ? $providedEvidence?->evidenceReference : null,
            'customer_identified' => $customerIdentified,
            'is_first_affiliate_conversion' => $affiliateFirst,
            'is_repeat_affiliate_conversion' => $affiliateRepeat,
            'affiliate_conversion_classification' => $affiliateClassification,
        ];
    }

    private function resolveClassificationEvidence(ConversionClassificationQuery $query): ?ConversionClassificationEvidence
    {
        $owner = OwnerContext::fromTypeAndId($query->ownerType, $query->ownerId);
        $resolved = OwnerContext::withOwner(
            $owner,
            fn (): ?ConversionClassificationEvidence => app(ConversionClassificationReader::class)->resolve($query),
        );

        return $resolved instanceof ConversionClassificationEvidence ? $resolved : null;
    }

    /** @param array<string, mixed> $payload */
    private function payloadClassificationEvidence(array $payload): ?ConversionClassificationEvidence
    {
        if (! array_key_exists('conversion_classification', $payload) || $payload['conversion_classification'] === null) {
            return null;
        }

        $evidence = $payload['conversion_classification'];

        if (! $evidence instanceof ConversionClassificationEvidence) {
            throw new InvalidArgumentException('Conversion classification evidence must implement the authoritative classification contract.');
        }

        return $evidence;
    }

    /** @param array<string, mixed> $payload */
    private function payloadString(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        if (! is_string($value)) {
            return null;
        }

        $value = mb_trim($value);

        return $value === '' ? null : $value;
    }

    /** @return Builder<AffiliateConversion> */
    private function priorAffiliatePurchaseQuery(
        ?string $ownerType,
        ?string $ownerId,
        string $customerType,
        string $customerId,
        ?string $programId,
    ): Builder {
        $query = $this->priorConversionQuery($ownerType, $ownerId)
            ->whereIn('conversion_type', ['purchase', 'renewal', 'recurring', 'subscription_renewal'])
            ->where('customer_type', $customerType)
            ->where('customer_id', $customerId);

        if ($programId !== null && $programId !== '') {
            $query->where('affiliate_program_id', $programId);
        }

        return $query;
    }

    /** @return Builder<AffiliateConversion> */
    private function priorConversionQuery(?string $ownerType, ?string $ownerId): Builder
    {
        $query = AffiliateConversion::query()
            ->withoutOwnerScope()
            ->whereNotIn('conversion_type', ['adjustment', 'reversal'])
            ->where('status', '!=', RejectedConversion::value());

        if ($ownerType === null || $ownerId === null) {
            $query->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $query->where('owner_type', $ownerType)->where('owner_id', $ownerId);
        }

        return $query;
    }

    private function normalizeConversionType(mixed $value): string
    {
        $type = is_string($value) ? mb_strtolower(mb_trim($value)) : '';

        return $type === '' ? 'purchase' : $type;
    }

    private function normalizeEventType(mixed $value): string
    {
        return is_string($value) && mb_trim($value) !== '' ? mb_trim($value) : 'purchase';
    }

    private function resolveCustomerIdentityPart(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = mb_trim($value);

        return $normalized === '' ? null : $normalized;
    }

    private function sameOwner(?string $leftType, string | int | null $leftId, ?string $rightType, string | int | null $rightId): bool
    {
        return $leftType === $rightType
            && ($leftId === null ? null : (string) $leftId) === ($rightId === null ? null : (string) $rightId);
    }

    private function connectionIdentity(): int
    {
        return spl_object_id((new AffiliateConversion)->getConnection());
    }

    private function resolveMinorAmount(mixed $value, callable $fallback): ?int
    {
        if ($value === null) {
            $resolved = $fallback();

            if ($resolved === null) {
                return null;
            }

            return (int) ($resolved instanceof Stringable ? (string) $resolved : $resolved);
        }

        if ($value instanceof Stringable) {
            return (int) (string) $value;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function buildConversionMetadata(array $metadata, float $weight, ?string $subjectType, ?string $subjectTitleSnapshot): array
    {
        $metadata = Arr::except($metadata, [
            'affiliate_id', 'affiliate_code', 'affiliate_attribution_id', 'affiliate_link_id',
            'subject_type', 'subject_key', 'subject_id', 'subject_instance',
            'subject_title_snapshot', 'voucher_code', 'channel', 'origin', 'source_ref',
            'sharer_user_id', 'actor_user_id', 'external_reference', 'conversion_type',
            'affiliate_program_id', 'commission_override', 'upline_levels', 'program_id', 'cart_identifier', 'cart_instance',
        ]);
        $metadata['weight'] = $weight;

        return $metadata;
    }

    private function shouldDispatch(string $flag): bool
    {
        return (bool) config("affiliates.events.{$flag}", true);
    }
}
