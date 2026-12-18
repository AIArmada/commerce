<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationEvidence;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationQuery;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionPricingContextReader;
use AIArmada\Affiliates\Features\Conversions\Api\PriorAffiliateConversionReader;
use AIArmada\Affiliates\Features\Conversions\Api\PurchaseHistoryStatus;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\Support\ConversionCustomerLock;
use AIArmada\Affiliates\Features\Identity\Api\ConversionBeneficiary;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Completed;
use AIArmada\Orders\States\Delivered;
use AIArmada\Orders\States\OnHold;
use AIArmada\Orders\States\Processing;
use AIArmada\Orders\States\Shipped;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use LogicException;

final readonly class BuildConversionPricingContext implements ConversionPricingContextReader
{
    public function __construct(private PriorAffiliateConversionReader $priorAffiliateConversions) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function build(ConversionBeneficiary $affiliate, array $payload, string $conversionType, string $eventType, ?string $customerType, ?string $customerId, ?string $programId, CarbonImmutable $occurredAt): array
    {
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
                ->exists()
                || $this->priorAffiliateConversions->hasPriorAffiliateConversion(
                    $ownerType,
                    $ownerId,
                    $customerType,
                    $customerId,
                    $programId !== null && $programId !== '' ? $programId : null,
                    $occurredAt,
                    spl_object_id((new AffiliateConversion)->getConnection()),
                );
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

    public function orderEvidence(?string $ownerType, ?string $ownerId, ?string $customerType, ?string $customerId, string $orderId, CarbonImmutable $occurredAt, int $connectionIdentity): ConversionClassificationEvidence
    {
        $connection = (new AffiliateConversion)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity) {
            throw new LogicException('Order classification evidence requires a shared database connection.');
        }

        $purchaseHistory = PurchaseHistoryStatus::Unknown;

        if ($customerType !== null && $customerType !== '' && $customerId !== null && $customerId !== '') {
            ConversionCustomerLock::acquire($connection, $ownerType, $ownerId, $customerType, $customerId);
            $purchaseHistory = $this->priorQualifyingOrderQuery(
                $orderId,
                $ownerType,
                $ownerId,
                $customerType,
                $customerId,
                $occurredAt,
            )->exists()
                ? PurchaseHistoryStatus::Repeat
                : PurchaseHistoryStatus::First;
        }

        return new ConversionClassificationEvidence(
            source: 'orders',
            purchaseHistory: $purchaseHistory,
            evidenceReference: 'order:' . $orderId,
        );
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

    /** @return Builder<Order> */
    private function priorQualifyingOrderQuery(
        string $orderId,
        ?string $ownerType,
        ?string $ownerId,
        string $customerType,
        string $customerId,
        CarbonImmutable $occurredAt,
    ): Builder {
        $query = Order::query()
            ->withoutOwnerScope()
            ->where('customer_type', $customerType)
            ->where('customer_id', $customerId)
            ->whereKeyNot($orderId)
            ->whereNotNull('paid_at')
            ->whereIn('status', [Processing::$name, OnHold::$name, Shipped::$name, Delivered::$name, Completed::$name])
            ->where(function (Builder $query) use ($orderId, $occurredAt): void {
                $query->where('paid_at', '<', $occurredAt)
                    ->orWhere(function (Builder $tie) use ($orderId, $occurredAt): void {
                        $tie->where('paid_at', '=', $occurredAt)
                            ->where('id', '<', $orderId);
                    });
            });

        if ($ownerType === null || $ownerId === null) {
            $query->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $query->where('owner_type', $ownerType)->where('owner_id', $ownerId);
        }

        return $query;
    }
}
