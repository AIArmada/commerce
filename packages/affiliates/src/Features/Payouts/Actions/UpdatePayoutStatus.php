<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Actions;

use AIArmada\Affiliates\Exceptions\PayoutCompletionBlockedException;
use AIArmada\Affiliates\Features\Conversions\Api\PayoutConversionSettlement;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutRelease;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutEvent;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutOperation;
use AIArmada\Affiliates\Features\Payouts\Queries\PayoutOperationQuery;
use AIArmada\Affiliates\Features\Payouts\States\CancelledPayout;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Payouts\States\FailedPayout;
use AIArmada\Affiliates\Features\Payouts\States\PayoutStatus;
use AIArmada\Affiliates\Features\Webhooks\Api\WebhookApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Closure;
use LogicException;

/**
 * Update the status of an affiliate payout.
 */
final readonly class UpdatePayoutStatus
{
    public function __construct(
        private WebhookApi $webhooks,
        private PayoutConversionSettlement $settlement,
        private PayoutRelease $release,
        private AssertPayoutCompletable $completionGate,
        private VerifyPayoutSettlement $verification,
    ) {}

    /**
     * Update the status of a payout.
     *
     * Only transitions declared on the payout state machine are allowed.
     * Completing a payout marks its conversions paid; failing or cancelling
     * releases the reserved funds back to the affiliate balance and returns
     * the conversions to approved so they can be paid again.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function handle(
        AffiliatePayout $payout,
        string $status,
        ?string $notes = null,
        array $metadata = [],
        bool $retainNote = false,
        ?string $providerLease = null,
        ?string $providerReference = null,
    ): AffiliatePayout {
        return ($this->prepare($payout, $status, $notes, $metadata, $retainNote, $providerLease, $providerReference))();
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return Closure(): AffiliatePayout
     */
    public function prepare(
        AffiliatePayout $payout,
        string $status,
        ?string $notes = null,
        array $metadata = [],
        bool $retainNote = false,
        ?string $providerLease = null,
        ?string $providerReference = null,
    ): Closure {
        if ((new AffiliatePayoutEvent)->getConnection() !== $payout->getConnection()
            || (new AffiliatePayoutOperation)->getConnection() !== $payout->getConnection()) {
            throw new LogicException('Payout status updates require a shared database connection.');
        }

        $connection = $payout->getConnection();

        $proof = null;
        $outcome = PayoutStatus::normalize($status);
        if ($outcome === CompletedPayout::value() || ($providerLease !== null && in_array($outcome, [FailedPayout::value(), CancelledPayout::value()], true))) {
            $preview = AffiliatePayout::query()->whereKey($payout->getKey())->firstOrFail();
            $proof = $this->verification->preview($preview, $outcome, $providerReference ?? $preview->external_reference, $providerLease);
        }

        return fn (): AffiliatePayout => $connection->transaction(function () use ($payout, $status, $notes, $metadata, $retainNote, $connection, $providerLease, $providerReference, $proof): AffiliatePayout {
            $locked = AffiliatePayout::query()->lockForUpdate()->whereKey($payout->getKey())->firstOrFail();
            $owner = OwnerContext::fromTypeAndIdOrFail($locked->owner_type, $locked->owner_id);

            return OwnerContext::withOwner($owner, function () use ($locked, $status, $notes, $metadata, $retainNote, $connection, $providerLease, $providerReference, $owner, $proof): AffiliatePayout {
                $from = $locked->status;
                $newStatus = PayoutStatus::fromString($status, $locked);

                if ($from->equals($newStatus::class)) {
                    return $locked->refresh();
                }

                $operation = null;
                if ($newStatus->equals(CompletedPayout::class) || $newStatus->equals(FailedPayout::class) || $newStatus->equals(CancelledPayout::class)) {
                    $operation = PayoutOperationQuery::forPayout($locked, $owner)->lockForUpdate()->first();
                    if (! PayoutOperationQuery::matchesPayout($locked, $operation)) {
                        throw new PayoutCompletionBlockedException('Payout reservation binding is missing or mismatched.');
                    }

                    if ($locked->external_reference !== null && $operation?->provider_reference !== null
                        && $locked->external_reference !== $operation->provider_reference) {
                        throw new PayoutCompletionBlockedException('Payout provider references conflict.');
                    }

                    $providerOutstanding = $operation !== null && in_array($operation->status, ['submitting', 'submitted', 'unknown', 'reversing'], true);

                    if (($providerOutstanding || $providerLease !== null)
                        && (! $providerOutstanding || $providerLease === null || $operation->lease_expires_at?->toISOString() !== $providerLease)) {
                        throw new PayoutCompletionBlockedException('An unresolved provider operation must be reconciled before changing payout status.');
                    }
                }

                $overrideReason = null;

                if ($newStatus->equals(CompletedPayout::class)) {
                    $locked->assertHomogeneousConversions();
                    $overrideReason = $this->completionGate->handle($locked);
                }

                if ($newStatus->equals(CompletedPayout::class)
                    || ($providerLease !== null && ($newStatus->equals(FailedPayout::class) || $newStatus->equals(CancelledPayout::class)))) {
                    $this->verification->record($locked, $operation, $proof, $newStatus->getValue(), $providerReference ?? $locked->external_reference);
                }

                $locked->status->transitionTo($newStatus::class);

                if (! $locked->refresh()->status->equals($newStatus::class)) {
                    throw new LogicException('Payout status transition was cancelled.');
                }

                if ($newStatus->equals(CompletedPayout::class) && $locked->paid_at === null) {
                    $locked->paid_at = CarbonImmutable::now();
                }

                if ($newStatus->equals(FailedPayout::class) && $locked->failed_at === null) {
                    $locked->failed_at = CarbonImmutable::now();
                }

                if ($newStatus->equals(CancelledPayout::class) && $locked->cancelled_at === null) {
                    $locked->cancelled_at = CarbonImmutable::now();
                }

                if ($retainNote && $notes !== null) {
                    $locked->metadata = array_merge($locked->metadata ?? [], ['notes' => $notes]);
                }

                if (! $locked->save()) {
                    throw new LogicException('Payout status write was cancelled.');
                }

                $this->syncConversions($locked, $newStatus);

                $event = AffiliatePayoutEvent::create([
                    'affiliate_payout_id' => $locked->getKey(),
                    'from_status' => $from->getValue(),
                    'to_status' => $newStatus->getValue(),
                    'metadata' => $metadata ?: null,
                    'notes' => $notes ?? ($overrideReason !== null ? 'Completed under payout override: ' . $overrideReason : null),
                ]);

                if (! $event->exists) {
                    throw new LogicException('Payout status event write was cancelled.');
                }

                $fresh = $locked->refresh();
                $payload = [
                    'id' => $fresh->getKey(),
                    'reference' => $fresh->reference,
                    'status' => $fresh->status->getValue(),
                    'total_minor' => $fresh->total_minor,
                    'currency' => $fresh->currency,
                ];

                $connection->afterCommit(fn () => $this->webhooks->dispatch('payout', $payload));

                return $fresh;
            });
        }, attempts: 3);
    }

    private function syncConversions(AffiliatePayout $payout, PayoutStatus $newStatus): void
    {
        $owner = $payout->owner;

        if ($newStatus->equals(CompletedPayout::class)) {
            OwnerContext::withOwner($owner, function () use ($payout): void {
                $this->settlement->complete((string) $payout->getKey());
                $this->syncOperation($payout, 'completed', CarbonImmutable::now());
            });

            return;
        }

        if ($newStatus->equals(FailedPayout::class) || $newStatus->equals(CancelledPayout::class)) {
            OwnerContext::withOwner($owner, function () use ($payout, $newStatus): void {
                $this->release->release((string) $payout->getKey());
                $this->syncOperation($payout, $newStatus->equals(FailedPayout::class) ? 'failed' : 'cancelled', CarbonImmutable::now());
            });
        }
    }

    private function syncOperation(AffiliatePayout $payout, string $status, CarbonImmutable $at): void
    {
        if ($payout->affiliate_payout_operation_id === null) {
            return;
        }

        $operation = AffiliatePayoutOperation::query()
            ->forOwner($payout->owner)
            ->whereKey($payout->affiliate_payout_operation_id)
            ->lockForUpdate()
            ->first();

        if ($operation === null) {
            throw new LogicException('Payout reservation operation is missing.');
        }

        if ($payout->settlement_confirmation_key !== null) {
            $operation->provider_reference = $payout->external_reference;
        }

        if (! $operation->forceFill([
            'status' => $status,
            'completed_at' => $at,
            'lease_expires_at' => null,
        ])->save()) {
            throw new LogicException('Payout operation status write was cancelled.');
        }
    }
}
