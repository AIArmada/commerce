<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\PayoutConversionSettlement;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReconciliation;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutRelease;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutEvent;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutOperation;
use AIArmada\Affiliates\Features\Payouts\Queries\PayoutOperationQuery;
use AIArmada\Affiliates\Features\Payouts\States\CancelledPayout;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Payouts\States\FailedPayout;
use AIArmada\Affiliates\Features\Payouts\States\PayoutStatus;
use AIArmada\Affiliates\Features\Payouts\States\PendingPayout;
use AIArmada\Affiliates\Features\Payouts\States\ProcessingPayout;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

final readonly class ReconcilePayout implements PayoutReconciliation
{
    public function __construct(
        private PayoutConversionSettlement $settlement,
        private PayoutRelease $release,
        private AssertPayoutCompletable $completionGate,
        private VerifyPayoutSettlement $verification,
    ) {}

    /** @param array<string, mixed> $externalData */
    public function reconcile(string $payoutId, string $externalStatus, array $externalData = []): bool
    {
        if (! Str::isUuid($payoutId)) {
            return false;
        }

        $statusClass = $this->mapExternalStatus($externalStatus);

        if ($statusClass === null) {
            return false;
        }

        $connection = (new AffiliatePayout)->getConnection();

        if ((new AffiliatePayoutOperation)->getConnection() !== $connection || (new AffiliatePayoutEvent)->getConnection() !== $connection) {
            throw new LogicException('Payout reconciliation requires a shared database connection.');
        }

        $proof = null;
        if (in_array($statusClass, [CompletedPayout::class, FailedPayout::class, CancelledPayout::class], true)) {
            $preview = AffiliatePayout::query()->forOwner()->find($payoutId);
            $reference = $externalData['reference'] ?? null;
            if ($preview !== null && is_string($reference) && mb_trim($reference) !== '') {
                $proof = $this->verification->preview($preview, $statusClass::value(), $reference);
            }
        }

        $changed = $connection->transaction(function () use ($payoutId, $statusClass, $externalData, $externalStatus, $proof): bool {
            $locked = AffiliatePayout::query()->forOwner()->lockForUpdate()->find($payoutId);

            if (! $locked instanceof AffiliatePayout || $locked->status->equals($statusClass)) {
                return false;
            }

            $operation = PayoutOperationQuery::forPayout($locked, $locked->owner)->lockForUpdate()->first();

            if (! PayoutOperationQuery::matchesPayout($locked, $operation)) {
                return false;
            }

            if ($operation instanceof AffiliatePayoutOperation) {
                if (in_array($operation->status, ['submitting', 'submitted', 'unknown', 'reversing'], true)
                    && $operation->lease_expires_at?->isFuture()) {
                    return false;
                }

                if (in_array($operation->status, ['reversing', 'reversed'], true)) {
                    return false;
                }
            }

            if (! $locked->status->canTransitionTo($statusClass)) {
                return false;
            }

            $fromStatus = $locked->status->getValue();
            $reference = isset($externalData['reference']) && is_string($externalData['reference'])
                ? $externalData['reference']
                : null;
            if ($reference !== null && mb_trim($reference) === '') {
                $reference = null;
            }

            $operationReference = $operation?->provider_reference;
            $storedReference = $locked->external_reference ?? $operationReference;

            if (($locked->external_reference !== null && $operationReference !== null
                    && $locked->external_reference !== $operationReference)
                || ($reference !== null && $storedReference !== null && $reference !== $storedReference)) {
                return false;
            }

            if (in_array($statusClass, [CompletedPayout::class, FailedPayout::class, CancelledPayout::class], true)
                && $reference === null) {
                return false;
            }

            $reference = $storedReference ?? $reference;

            $providerStatus = isset($externalData['status']) && is_string($externalData['status'])
                ? mb_substr($externalData['status'], 0, 64)
                : mb_strtolower($externalStatus);
            $newStatus = PayoutStatus::fromString($statusClass, $locked);

            $overrideReason = null;

            if ($newStatus->equals(CompletedPayout::class)) {
                $locked->assertHomogeneousConversions();
                $overrideReason = $this->completionGate->handle($locked);
            }

            if (in_array($statusClass, [CompletedPayout::class, FailedPayout::class, CancelledPayout::class], true)) {
                $this->verification->record($locked, $operation, $proof, $newStatus->getValue(), $reference);
            }

            $metadata = array_merge($locked->metadata ?? [], array_filter([
                'reconciled_at' => CarbonImmutable::now()->toIso8601String(),
                'provider_status' => $providerStatus,
                'external_reference' => $reference,
                'external_data' => $externalData === [] ? null : $externalData,
            ], static fn (mixed $value): bool => $value !== null && $value !== ''));

            $locked->status->transitionTo($statusClass);

            if (! $locked->refresh()->status->equals($statusClass)) {
                throw new LogicException('Payout reconciliation transition was cancelled.');
            }

            if (! $locked->forceFill([
                'paid_at' => $newStatus->equals(CompletedPayout::class) ? CarbonImmutable::now() : $locked->paid_at,
                'failed_at' => $newStatus->equals(FailedPayout::class) ? CarbonImmutable::now() : $locked->failed_at,
                'cancelled_at' => $newStatus->equals(CancelledPayout::class) ? CarbonImmutable::now() : $locked->cancelled_at,
                'external_reference' => $reference,
                'metadata' => $metadata,
            ])->save()) {
                throw new LogicException('Payout reconciliation write was cancelled.');
            }

            if ($operation instanceof AffiliatePayoutOperation) {
                if (! $operation->forceFill([
                    'status' => match (true) {
                        $newStatus->equals(CompletedPayout::class) => 'completed',
                        $newStatus->equals(FailedPayout::class) => 'failed',
                        $newStatus->equals(CancelledPayout::class) => 'cancelled',
                        default => $reference !== null
                            || $operation->provider_reference !== null
                            || $operation->provider_route_reference !== null
                            || in_array($operation->status, ['submitting', 'submitted', 'unknown'], true)
                                ? 'submitted'
                                : $operation->status,
                    },
                    'provider_reference' => $reference,
                    'last_error_code' => $newStatus->equals(FailedPayout::class) ? 'PROVIDER_RECONCILED_FAILURE' : null,
                    'completed_at' => $newStatus->equals(CompletedPayout::class) || $newStatus->equals(FailedPayout::class) || $newStatus->equals(CancelledPayout::class) ? CarbonImmutable::now() : null,
                    'lease_expires_at' => null,
                ])->save()) {
                    throw new LogicException('Payout reconciliation operation write was cancelled.');
                }
            }

            $this->syncConversions($locked, $newStatus);

            $event = AffiliatePayoutEvent::query()->create([
                'affiliate_payout_id' => $locked->getKey(),
                'from_status' => $fromStatus,
                'to_status' => $newStatus->getValue(),
                'notes' => 'Provider status reconciled to ' . $newStatus->getValue() . ($overrideReason !== null ? ' under payout override: ' . $overrideReason : ''),
                'metadata' => ['provider_status' => $providerStatus],
            ]);

            if (! $event->exists) {
                throw new LogicException('Payout reconciliation event write was cancelled.');
            }

            return true;
        }, attempts: 3);

        return $changed;
    }

    private function syncConversions(AffiliatePayout $payout, PayoutStatus $newStatus): void
    {
        OwnerContext::withOwner($payout->owner, function () use ($payout, $newStatus): void {
            if ($newStatus->equals(CompletedPayout::class)) {
                $this->settlement->complete((string) $payout->getKey());
            } elseif ($newStatus->equals(FailedPayout::class) || $newStatus->equals(CancelledPayout::class)) {
                $this->release->release((string) $payout->getKey());
            }
        });
    }

    private function mapExternalStatus(string $status): ?string
    {
        return match (mb_strtolower($status)) {
            'completed', 'paid', 'success', 'succeeded' => CompletedPayout::class,
            'failed', 'declined', 'rejected', 'error' => FailedPayout::class,
            'pending', 'created' => PendingPayout::class,
            'processing', 'in_progress' => ProcessingPayout::class,
            'cancelled', 'canceled' => CancelledPayout::class,
            default => null,
        };
    }
}
