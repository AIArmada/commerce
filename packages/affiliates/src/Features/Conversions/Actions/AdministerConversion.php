<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Enums\ConversionStatus as Status;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Api\TicketCommissionConversionCriteria;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class AdministerConversion implements ConversionAdministration
{
    public function __construct(
        private ApplyConversionAccounting $accounting,
        private ReverseAffiliateConversion $reverser,
        private VoidAffiliateConversion $voider,
    ) {}

    public function conversionModelClass(): string
    {
        return AffiliateConversion::class;
    }

    /** @return array<string, string> */
    public function conversionStatusOptions(): array
    {
        return ConversionStatus::options();
    }

    public function conversionStatusColor(string $status): string
    {
        return ConversionStatus::colorFor($status);
    }

    public function conversionStatusLabel(string $status): string
    {
        return ConversionStatus::labelFor($status);
    }

    public function conversionCanTransitionTo(string $currentStatus, string $targetStatus): bool
    {
        $model = new AffiliateConversion;
        $model->setAttribute('status', $currentStatus);

        return $model->status->canTransitionTo(ConversionStatus::resolveStateClassFor($targetStatus, $model));
    }

    public function normalizeConversionStatus(string $status): string
    {
        return ConversionStatus::normalize($status);
    }

    public function transition(string $conversionId, string $status): bool
    {
        $status = Status::from($status);

        return (new AffiliateConversion)->getConnection()->transaction(function () use ($conversionId, $status): bool {
            $conversion = $this->lockConversion($conversionId);
            $target = ConversionStatus::resolveStateClassFor($status->value, $conversion);

            if ($conversion->status->equals($target)) {
                return true;
            }

            if ($status === Status::Rejected && $conversion->conversion_type === 'external') {
                $this->voider->handle($conversion, 'Administrative rejection');

                return true;
            }

            if ($status === Status::Reversed) {
                $this->reverser->handle($conversion, 'Administrative reversal');

                return true;
            }

            if (in_array($status, [Status::Rejected, Status::Paid], true)) {
                $conversion->assertNotReservedByOpenPayout();
            }

            $previous = $conversion->status;

            if ($status === Status::Approved) {
                $conversion->approved_at = $conversion->approved_at ?? CarbonImmutable::now();
                $conversion->rejected_at = null;
                $conversion->reversed_at = null;
                $conversion->paid_at = null;
            } elseif ($status === Status::Paid) {
                $conversion->approved_at = $conversion->approved_at ?? CarbonImmutable::now();
                $conversion->paid_at = $conversion->paid_at ?? CarbonImmutable::now();
                $conversion->rejected_at = null;
                $conversion->reversed_at = null;
            } elseif ($status === Status::Rejected) {
                $conversion->rejected_at = $conversion->rejected_at ?? CarbonImmutable::now();
                $conversion->reversed_at = null;
                $conversion->paid_at = null;
            } else {
                $conversion->approved_at = null;
                $conversion->rejected_at = null;
                $conversion->reversed_at = null;
                $conversion->paid_at = null;
            }

            $conversion->status->transitionTo($target);
            $this->accounting->handle($conversion, $previous);

            return true;
        }, attempts: 3);
    }

    public function reverse(string $conversionId, string $reason): void
    {
        (new AffiliateConversion)->getConnection()->transaction(function () use ($conversionId, $reason): void {
            $this->reverser->handle($this->lockConversion($conversionId), $reason);
        }, attempts: 3);
    }

    public function findTicketCommissionConversionId(TicketCommissionConversionCriteria $criteria): ?string
    {
        $matches = AffiliateConversion::query()
            ->where('owner_type', $criteria->ownerType)
            ->where('owner_id', $criteria->ownerId)
            ->where('affiliate_id', $criteria->affiliateId)
            ->where('affiliate_attribution_id', $criteria->attributionId)
            ->where('affiliate_program_id', $criteria->programId)
            ->where('external_reference', $criteria->externalReference)
            ->where('conversion_type', 'purchase')
            ->where('origin', 'event_ticket_checkout')
            ->where('subject_type', $criteria->subjectType)
            ->where('subject_key', $criteria->subjectKey)
            ->where('subject_id', $criteria->subjectKey)
            ->where('source_ref', $criteria->externalReference)
            ->where('metadata->order_id', $criteria->orderId)
            ->where('metadata->registration_id', $criteria->registrationId)
            ->where('metadata->order_item_id', $criteria->orderItemId)
            ->orderBy('id')->limit(2)->lockForUpdate()->get();

        if ($matches->count() !== 1) {
            return null;
        }

        return (string) $matches->first()?->getKey();
    }

    public function reverseTicketCommission(string $conversionId, string $reason): string
    {
        $reversal = $this->reverser->handle($this->lockConversion($conversionId), $reason);

        return (string) $reversal->getKey();
    }

    public function voidConversion(string $conversionId, string $reason): void
    {
        (new AffiliateConversion)->getConnection()->transaction(function () use ($conversionId, $reason): void {
            $this->voider->handle($this->lockConversion($conversionId), $reason);
        }, attempts: 3);
    }

    private function lockConversion(string $conversionId): AffiliateConversion
    {
        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            OwnerWriteGuard::findOrFailForOwner(AffiliateConversion::class, $conversionId);
        }

        $conversion = AffiliateConversion::query()->lockForUpdate()->findOrFail($conversionId);

        if ($conversion->conversion_type === 'adjustment') {
            throw new InvalidArgumentException('Manage adjustment status through its original conversion.');
        }

        return $conversion;
    }
}
