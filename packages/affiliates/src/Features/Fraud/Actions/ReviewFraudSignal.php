<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Fraud\Actions;

use AIArmada\Affiliates\Events\AffiliateConversionFraudConfirmed;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionInspectionReader;
use AIArmada\Affiliates\Features\Fraud\Api\FraudReviewApi;
use AIArmada\Affiliates\Features\Fraud\Api\FraudReviewResult;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalReference;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalStatus;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;

final readonly class ReviewFraudSignal implements FraudReviewApi
{
    public function __construct(
        private ConversionAdministration $conversions,
        private ConversionInspectionReader $inspection,
        private AffiliateLifecycleReader $affiliates,
        private AffiliateProfileReader $profiles,
        private AttributionConversionReader $attributions,
    ) {}

    public function execute(string $signalId, FraudSignalStatus $status, ?string $reviewedBy, ?string $reviewNotes = null, bool $rejectLinkedConversion = false): FraudReviewResult
    {
        if ($status === FraudSignalStatus::Detected) {
            throw new InvalidArgumentException('Detected is not a valid manual review outcome.');
        }

        $connection = (new AffiliateFraudSignal)->getConnection();

        return $connection->transaction(function () use ($signalId, $status, $reviewedBy, $reviewNotes, $rejectLinkedConversion, $connection): FraudReviewResult {
            $preview = AffiliateFraudSignal::query()->whereKey($signalId)->firstOrFail();
            $previewConversion = $preview->conversion_id !== null
                ? $this->inspection->find((string) $preview->conversion_id)
                : null;

            if ($previewConversion !== null) {
                OwnerContext::withOwner(OwnerContext::fromTypeAndId($previewConversion->ownerType, $previewConversion->ownerId), function () use ($preview, $previewConversion, $connection): void {
                    $this->inspection->lock($previewConversion->id, spl_object_id($connection));
                    $this->profiles->lock((string) $preview->affiliate_id, spl_object_id($connection), includeGlobal: true);

                    if ($previewConversion->attributionId !== null) {
                        $this->attributions->lockForOutcome($previewConversion->attributionId, spl_object_id($connection));
                    }
                });
            } else {
                $this->profiles->lock((string) $preview->affiliate_id, spl_object_id($connection), includeGlobal: true);
            }

            $signal = AffiliateFraudSignal::query()->whereKey($signalId)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now();
            $attributes = [
                'status' => $status,
                'reviewed_at' => $now,
                'reviewed_by' => $reviewedBy,
            ];

            if ($status === FraudSignalStatus::Dismissed) {
                $attributes['dismissed_at'] = $now;
                $attributes['confirmed_at'] = null;
            }

            if ($status === FraudSignalStatus::Confirmed) {
                $attributes['confirmed_at'] = $now;
                $attributes['dismissed_at'] = null;
            }

            if ($status === FraudSignalStatus::Reviewed) {
                $attributes['dismissed_at'] = null;
                $attributes['confirmed_at'] = null;
            }

            if ($reviewNotes !== null && mb_trim($reviewNotes) !== '') {
                $attributes['evidence'] = array_merge($signal->evidence ?? [], ['review_notes' => mb_trim($reviewNotes)]);
            }

            if (! $signal->update($attributes)) {
                throw new RuntimeException('Fraud review persistence was vetoed.');
            }
            $rejectionError = null;

            if ($status === FraudSignalStatus::Confirmed && $signal->conversion_id !== null) {
                $conversion = $this->inspection->lock($signal->conversion_id, spl_object_id($signal->getConnection()));
                $affiliate = $this->affiliates->findById((string) $signal->affiliate_id);

                if ($conversion === null || $affiliate === null
                    || $conversion->affiliateId !== (string) $signal->affiliate_id
                    || $conversion->ownerType !== $affiliate->reference->ownerType
                    || $conversion->ownerId !== $affiliate->reference->ownerId) {
                    if ($rejectLinkedConversion) {
                        $rejectionError = 'The linked conversion does not belong to the reviewed affiliate.';
                    }
                } else {
                    if ($rejectLinkedConversion) {
                        try {
                            $this->conversions->voidConversion($conversion->id, sprintf('Fraud review rejected linked conversion (signal %s).', $signalId));
                        } catch (InvalidArgumentException $exception) {
                            $rejectionError = $exception->getMessage();
                        }
                    }

                    if ($conversion->idempotencyKey !== null && preg_match('/^[a-f0-9]{64}$/D', $conversion->idempotencyKey) === 1) {
                        AffiliateConversionFraudConfirmed::dispatch(
                            new FraudSignalReference($signalId, $conversion->affiliateId, $conversion->id, $signal->touchpoint_id),
                            $affiliate->reference,
                            $conversion->attributionId,
                            $conversion->idempotencyKey,
                            $conversion->externalReference,
                        );
                    }
                }
            }

            return new FraudReviewResult($signalId, $rejectionError);
        }, attempts: 3);
    }
}
