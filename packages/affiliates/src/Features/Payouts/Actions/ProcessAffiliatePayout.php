<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Actions;

use AIArmada\Affiliates\Contracts\PayoutProcessorRegistry;
use AIArmada\Affiliates\Data\PayoutResult;
use AIArmada\Affiliates\Exceptions\PayoutCompletionBlockedException;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReconciliation;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutEvent;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutMethod;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutOperation;
use AIArmada\Affiliates\Features\Payouts\Queries\PayoutOperationQuery;
use AIArmada\Affiliates\Features\Payouts\Queries\PayoutRequestQuery;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Payouts\States\FailedPayout;
use AIArmada\Affiliates\Features\Payouts\States\PendingPayout;
use AIArmada\Affiliates\Features\Payouts\States\ProcessingPayout;
use AIArmada\Affiliates\Support\PayoutRouting;
use AIArmada\CommerceSupport\Support\ExternalCallBoundary;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;
use Throwable;

final readonly class ProcessAffiliatePayout
{
    public function __construct(
        private PayoutProcessorRegistry $factory,
        private UpdatePayoutStatus $updatePayoutStatus,
        private AssertPayoutCompletable $completionGate,
        private AffiliateAccessGuard $accessGuard,
        private AffiliateProfileReader $profiles,
    ) {}

    public function handle(AffiliatePayout $payout): PayoutResult
    {
        if (! ExternalCallBoundary::isOpen($payout->getConnection())) {
            throw new PayoutCompletionBlockedException('Payout processing requires an outermost committed transaction boundary.');
        }

        $this->accessGuard->assertConnection(spl_object_id($payout->getConnection()));

        if ((new AffiliatePayoutEvent)->getConnection() !== $payout->getConnection()
            || (new AffiliatePayoutMethod)->getConnection() !== $payout->getConnection()
            || (new AffiliatePayoutOperation)->getConnection() !== $payout->getConnection()) {
            throw new LogicException('Payout processing requires a shared database connection.');
        }

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            OwnerWriteGuard::findOrFailForOwner(
                AffiliatePayout::class,
                $payout->getKey(),
                includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal(),
            );
        }

        try {
            $connection = $payout->getConnection();
            $claim = $connection->transaction(function () use ($payout): array {
                $lockedQuery = AffiliatePayout::query();

                if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
                    $lockedQuery->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal());
                }

                $locked = $lockedQuery->lockForUpdate()->find($payout->getKey());

                if (! $locked instanceof AffiliatePayout) {
                    return ['error' => PayoutResult::failure('The payout operation is missing.', 'MISSING_PAYOUT_OPERATION')];
                }

                return OwnerContext::withOwner($this->ownerContext($locked), function () use ($locked): array {
                    $operation = PayoutOperationQuery::forPayout($locked, $locked->owner)->lockForUpdate()->first();

                    if (! $operation instanceof AffiliatePayoutOperation) {
                        return ['error' => PayoutResult::failure('The payout operation is missing.', 'MISSING_PAYOUT_OPERATION')];
                    }

                    if ($operation->payer_reference !== $locked->payer_reference) {
                        return ['error' => PayoutResult::unknown('PAYOUT_PAYER_MISMATCH')];
                    }

                    if (! PayoutOperationQuery::matchesPayout($locked, $operation)) {
                        return ['error' => PayoutResult::unknown('PAYOUT_RESERVATION_MISMATCH')];
                    }

                    if ($locked->external_reference !== null && $operation->provider_reference !== null
                        && $locked->external_reference !== $operation->provider_reference) {
                        return ['error' => PayoutResult::unknown('PAYOUT_PROVIDER_REFERENCE_CONFLICT')];
                    }

                    if ($locked->status->equals(CompletedPayout::class)) {
                        $reference = $locked->external_reference ?? $operation->provider_reference;

                        return ['error' => $reference !== null && mb_trim($reference) !== ''
                            ? PayoutResult::success($reference)
                            : PayoutResult::unknown('MISSING_PROVIDER_REFERENCE')];
                    }

                    if ($locked->status->equals(FailedPayout::class)) {
                        return ['error' => PayoutResult::failure('The payout has already failed.', 'PAYOUT_ALREADY_FAILED')];
                    }

                    if (in_array($operation->status, ['reversing', 'reversed'], true)) {
                        return ['error' => PayoutResult::unknown('PAYOUT_REVERSAL_IN_PROGRESS')];
                    }

                    $affiliate = $this->profiles->matchesMorphType($locked->payee_type) && $locked->payee_id !== null
                        ? $this->profiles->lock($locked->payee_id, spl_object_id($locked->getConnection()))
                        : null;

                    if ($affiliate === null) {
                        return ['error' => PayoutResult::failure('The payout affiliate is missing.', 'MISSING_PAYOUT_AFFILIATE')];
                    }

                    if ($operation->affiliate_id !== $affiliate->reference->id
                        || $operation->affiliate_payout_id !== (string) $locked->getKey()) {
                        return ['error' => PayoutResult::failure('The payout payee or operation does not match the reservation.', 'PAYOUT_RESERVATION_MISMATCH')];
                    }

                    $needsReconciliation = in_array($operation->status, ['submitting', 'unknown', 'submitted'], true)
                        || $operation->provider_reference !== null;

                    if ($needsReconciliation && $operation->lease_expires_at?->isFuture()) {
                        return ['error' => PayoutResult::unknown('PAYOUT_LEASE_ACTIVE')];
                    }

                    $method = $operation->provider_route_reference === null
                        ? AffiliatePayoutMethod::query()->where('affiliate_id', $affiliate->reference->id)
                            ->where('is_default', true)->orderBy('id')->lockForUpdate()->first()
                        : null;

                    if ($operation->provider_route_reference === null && $method === null) {
                        if ($needsReconciliation) {
                            $operation->refresh();
                            $wasUnknown = $operation->status === 'unknown'
                                && $operation->last_error_code === 'NO_DEFAULT_PAYOUT_METHOD';
                            if (! $operation->forceFill([
                                'status' => 'unknown',
                                'last_error_code' => 'NO_DEFAULT_PAYOUT_METHOD',
                                'lease_expires_at' => null,
                            ])->save()) {
                                throw new LogicException('Payout provider state write was cancelled.');
                            }

                            if (! $wasUnknown) {
                                $event = AffiliatePayoutEvent::query()->create([
                                    'affiliate_payout_id' => $locked->getKey(),
                                    'from_status' => $locked->status->getValue(),
                                    'to_status' => $locked->status->getValue(),
                                    'notes' => 'Provider reconciliation required, but no default payout method is configured.',
                                ]);

                                if (! $event->exists) {
                                    throw new LogicException('Payout provider event write was cancelled.');
                                }
                            }

                            return ['error' => PayoutResult::unknown('NO_DEFAULT_PAYOUT_METHOD')];
                        }

                        $locked = $this->updatePayoutStatus->handle(
                            $locked,
                            FailedPayout::value(),
                            'No default payout method is configured.',
                        );
                        $operation->refresh();
                        if (! $operation->forceFill(['status' => 'failed', 'last_error_code' => 'NO_DEFAULT_PAYOUT_METHOD'])->save()) {
                            throw new LogicException('Payout provider state write was cancelled.');
                        }

                        return ['error' => PayoutResult::failure('No default payout method is configured.', 'NO_DEFAULT_PAYOUT_METHOD')];
                    }

                    if (! $locked->status->equals(PendingPayout::class)
                        && ! $locked->status->equals(ProcessingPayout::class)
                        && ! $needsReconciliation) {
                        return ['error' => PayoutResult::failure('The payout is not processable.', 'PAYOUT_NOT_PROCESSABLE')];
                    }

                    $routeFields = [];
                    if ($operation->provider_route_reference !== null) {
                        if ($operation->provider_method_type === null
                            || $operation->provider_route_reference !== PayoutRouting::route($locked->payer_reference, $operation->provider_method_type)) {
                            return ['error' => PayoutResult::unknown('PAYOUT_PROVIDER_ROUTE_CONFLICT')];
                        }

                        $operation->frozenMethodDetails();
                    } else {
                        if (in_array($operation->status, ['submitting', 'submitted', 'unknown'], true) || $operation->provider_reference !== null || $locked->external_reference !== null) {
                            return ['error' => PayoutResult::unknown('PAYOUT_PROVIDER_ROUTE_MISSING')];
                        }

                        $routeFields = [
                            'provider_method_type' => $method->type->value,
                            'provider_route_reference' => PayoutRouting::route($locked->payer_reference, $method->type->value),
                            'provider_method_fingerprint' => hash('sha256', json_encode([$method->getKey(), $method->details], JSON_THROW_ON_ERROR)),
                            'provider_method_snapshot' => ['id' => $method->getKey(), 'details' => $method->details],
                        ];
                    }

                    $locked = $this->updatePayoutStatus->handle(
                        $locked,
                        ProcessingPayout::value(),
                        'Payout claimed for processing.',
                    );
                    $operation->refresh();
                    if (! $operation->forceFill([
                        ...$routeFields,
                        'status' => in_array($operation->status, ['submitting', 'unknown', 'submitted'], true) ? $operation->status : 'submitting',
                        'lease_expires_at' => CarbonImmutable::now()->addMinutes(5),
                    ])->save()) {
                        throw new LogicException('Payout provider state write was cancelled.');
                    }
                    $leaseExpiresAt = $operation->fresh()?->lease_expires_at?->toISOString();

                    return [
                        'payout' => $locked->fresh(),
                        'request' => PayoutRequestQuery::fromPayout($locked),
                        'reconcile' => $needsReconciliation,
                        'lease_expires_at' => $leaseExpiresAt,
                    ];
                });
            }, attempts: 3);

            if (isset($claim['error'])) {
                return $claim['error'];
            }

            /** @var AffiliatePayout $claimedPayout */
            $claimedPayout = $claim['payout'];
            $processor = PayoutRouting::processor($claim['request'], $this->factory);
            $knownReference = $claim['request']->externalReference;

            if ($claim['reconcile']) {
                $providerStatus = $processor->getStatus($claim['request']);
                $status = $providerStatus->status;

                if ($status === 'completed') {
                    return $this->recordResult(
                        $claimedPayout,
                        $providerStatus->externalReference !== null && mb_trim($providerStatus->externalReference) !== ''
                            ? PayoutResult::success($providerStatus->externalReference)
                            : PayoutResult::unknown('MISSING_PROVIDER_REFERENCE', $knownReference),
                        leaseExpiresAt: $claim['lease_expires_at'],
                        knownReference: $knownReference,
                    );
                }

                if (in_array($status, ['failed', 'cancelled'], true)) {
                    return $this->recordResult(
                        $claimedPayout,
                        PayoutResult::failure(
                            'The provider reported a failed payout.',
                            'PROVIDER_RECONCILED_FAILURE',
                            $providerStatus->externalReference,
                        ),
                        leaseExpiresAt: $claim['lease_expires_at'],
                        knownReference: $knownReference,
                    );
                }

                if ($status !== 'not_found') {
                    return $this->recordResult(
                        $claimedPayout,
                        PayoutResult::unknown('PROVIDER_RECONCILIATION_REQUIRED', $providerStatus->externalReference),
                        leaseExpiresAt: $claim['lease_expires_at'],
                        knownReference: $knownReference,
                    );
                }
            }

            try {
                $claimedPayout->assertHomogeneousConversions();
                $this->completionGate->handle($claimedPayout, false);
            } catch (InvalidArgumentException $exception) {
                throw new PayoutCompletionBlockedException($exception->getMessage(), previous: $exception);
            }

            if ($claim['reconcile'] && $knownReference !== null && mb_trim($knownReference) !== '') {
                return $this->recordResult(
                    $claimedPayout,
                    PayoutResult::unknown('PROVIDER_REFERENCE_NOT_FOUND', $knownReference),
                    leaseExpiresAt: $claim['lease_expires_at'],
                    knownReference: $knownReference,
                );
            }

            return $this->recordResult(
                $claimedPayout,
                $processor->process($claim['request']),
                leaseExpiresAt: $claim['lease_expires_at'],
                knownReference: $knownReference,
            );
        } catch (Throwable $throwable) {
            report($throwable);

            if ($throwable instanceof PayoutCompletionBlockedException) {
                return $this->recordResult(
                    $claim['payout'] ?? $payout,
                    PayoutResult::unknown(PayoutReconciliation::COMPLETION_BLOCKED_CODE, $claim['request']->externalReference ?? null),
                    'Completion blocked: ' . $throwable->getMessage(),
                    $claim['lease_expires_at'] ?? null,
                    $claim['request']->externalReference ?? null,
                );
            }

            return $this->recordResult(
                $claim['payout'] ?? $payout,
                PayoutResult::unknown('PAYOUT_PROCESSING_EXCEPTION', $claim['request']->externalReference ?? null),
                leaseExpiresAt: $claim['lease_expires_at'] ?? null,
                knownReference: $claim['request']->externalReference ?? null,
            );
        }
    }

    private function recordResult(
        AffiliatePayout $payout,
        PayoutResult $result,
        ?string $notes = null,
        ?string $leaseExpiresAt = null,
        ?string $knownReference = null,
    ): PayoutResult {
        try {
            return $this->persistResult($payout, $result, $notes, $leaseExpiresAt, $knownReference);
        } catch (PayoutCompletionBlockedException $exception) {
            return $this->persistResult(
                $payout,
                PayoutResult::unknown('PAYOUT_COMPLETION_BLOCKED', $result->externalReference ?? $knownReference),
                'Completion blocked: ' . $exception->getMessage(),
                $leaseExpiresAt,
                $knownReference,
            );
        }
    }

    private function persistResult(
        AffiliatePayout $payout,
        PayoutResult $result,
        ?string $notes,
        ?string $leaseExpiresAt,
        ?string $knownReference,
    ): PayoutResult {
        if ($result->getStatus() === 'completed' && mb_trim((string) $result->externalReference) === '') {
            $result = PayoutResult::unknown('MISSING_PROVIDER_REFERENCE', $knownReference);
        }

        $connection = $payout->getConnection();
        $transition = null;
        if ($leaseExpiresAt !== null && in_array($result->getStatus(), ['completed', 'failed'], true)) {
            $reference = $knownReference ?? $result->externalReference;
            $metadata = array_filter([
                'provider' => $result->metadata['provider'] ?? null,
                'provider_status' => $result->getStatus(),
            ], static fn (mixed $value): bool => $value !== null && $value !== '');
            $transition = $this->updatePayoutStatus->prepare(
                $payout,
                $result->getStatus() === 'completed' ? CompletedPayout::value() : FailedPayout::value(),
                $result->getStatus() === 'completed'
                    ? 'Provider outcome: completed'
                    : 'Provider outcome: failed' . ($result->failureCode !== null ? ' (' . $result->failureCode . ')' : ''),
                $metadata,
                providerLease: $leaseExpiresAt,
                providerReference: $reference,
            );
        }

        $recorded = $connection->transaction(function () use ($payout, $result, $notes, $leaseExpiresAt, $knownReference, $transition): ?PayoutResult {
            $lockedQuery = AffiliatePayout::query();

            if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
                $lockedQuery->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal());
            }

            $locked = $lockedQuery->lockForUpdate()->find($payout->getKey());

            if (! $locked instanceof AffiliatePayout) {
                return null;
            }

            return OwnerContext::withOwner($this->ownerContext($locked), function () use ($locked, $result, $notes, $leaseExpiresAt, $knownReference, $transition): ?PayoutResult {
                $operation = PayoutOperationQuery::forPayout($locked, $locked->owner)->lockForUpdate()->first();

                if (! $operation instanceof AffiliatePayoutOperation) {
                    return null;
                }

                if (! PayoutOperationQuery::matchesPayout($locked, $operation)) {
                    return null;
                }

                if ($locked->status->equals(CompletedPayout::class) || $locked->status->equals(FailedPayout::class)) {
                    return null;
                }

                if ($leaseExpiresAt === null || $operation->lease_expires_at?->toISOString() !== $leaseExpiresAt) {
                    return null;
                }

                $storedReference = $operation->provider_reference ?? $locked->external_reference;
                if (($locked->external_reference !== null && $operation->provider_reference !== null
                        && $locked->external_reference !== $operation->provider_reference)
                    || ($knownReference !== null && $storedReference !== null && $knownReference !== $storedReference)) {
                    return null;
                }

                $canonicalReference = $storedReference ?? $knownReference;
                $reportedReference = $result->externalReference;
                if ($reportedReference !== null && mb_trim($reportedReference) === '') {
                    $reportedReference = null;
                }

                if ($canonicalReference !== null && $reportedReference !== null && $canonicalReference !== $reportedReference) {
                    $result = PayoutResult::unknown('PAYOUT_PROVIDER_REFERENCE_CONFLICT', $canonicalReference);
                    $reportedReference = null;
                }

                $fromStatus = $locked->status->getValue();
                $reference = $canonicalReference ?? $reportedReference;
                $metadata = array_filter([
                    'provider' => $result->metadata['provider'] ?? null,
                    'provider_status' => $result->getStatus(),
                ], static fn (mixed $value): bool => $value !== null && $value !== '');

                $eventRecorded = false;

                if ($result->getStatus() === 'completed') {
                    $locked = $transition === null
                        ? throw new PayoutCompletionBlockedException('Prepared payout settlement is missing.')
                        : $transition();
                    $reference = $locked->external_reference ?? $reference;
                    $operation->refresh();
                    if (! $locked->forceFill([
                        'external_reference' => $reference,
                        'metadata' => array_merge($locked->metadata ?? [], $metadata),
                    ])->save()) {
                        throw new LogicException('Payout provider state write was cancelled.');
                    }
                    if (! $operation->forceFill([
                        'status' => 'completed',
                        'provider_reference' => $reference,
                        'last_error_code' => null,
                        'completed_at' => CarbonImmutable::now(),
                        'lease_expires_at' => null,
                    ])->save()) {
                        throw new LogicException('Payout provider state write was cancelled.');
                    }
                    $eventRecorded = true;
                } elseif ($result->isPending()) {
                    if (! $locked->forceFill([
                        'status' => ProcessingPayout::class,
                        'external_reference' => $reference,
                        'metadata' => array_merge($locked->metadata ?? [], $metadata),
                    ])->save()) {
                        throw new LogicException('Payout provider state write was cancelled.');
                    }
                    if (! $operation->forceFill([
                        'status' => 'submitted',
                        'provider_reference' => $reference,
                        'last_error_code' => null,
                        'lease_expires_at' => null,
                    ])->save()) {
                        throw new LogicException('Payout provider state write was cancelled.');
                    }
                } elseif ($result->isUnknown()) {
                    if (! $locked->forceFill([
                        'status' => ProcessingPayout::class,
                        'external_reference' => $reference,
                        'metadata' => array_merge($locked->metadata ?? [], ['provider_status' => 'unknown']),
                    ])->save()) {
                        throw new LogicException('Payout provider state write was cancelled.');
                    }
                    if (! $operation->forceFill([
                        'status' => 'unknown',
                        'provider_reference' => $reference,
                        'last_error_code' => $result->failureCode,
                        'lease_expires_at' => null,
                    ])->save()) {
                        throw new LogicException('Payout provider state write was cancelled.');
                    }
                } else {
                    $locked = $transition === null
                        ? throw new PayoutCompletionBlockedException('Prepared payout settlement is missing.')
                        : $transition();
                    $reference = $locked->external_reference ?? $reference;
                    $operation->refresh();
                    if (! $locked->forceFill(['external_reference' => $reference])->save()) {
                        throw new LogicException('Payout provider state write was cancelled.');
                    }
                    if (! $operation->forceFill([
                        'status' => 'failed',
                        'provider_reference' => $reference,
                        'last_error_code' => $result->failureCode,
                        'lease_expires_at' => null,
                        'completed_at' => CarbonImmutable::now(),
                    ])->save()) {
                        throw new LogicException('Payout provider state write was cancelled.');
                    }
                    $eventRecorded = true;
                }

                if (! $eventRecorded) {
                    $toStatus = $locked->refresh()->status->getValue();
                    $event = AffiliatePayoutEvent::query()->create([
                        'affiliate_payout_id' => $locked->getKey(),
                        'from_status' => $fromStatus,
                        'to_status' => $toStatus,
                        'notes' => $notes ?? 'Provider outcome: ' . $result->getStatus() . ($result->failureCode !== null ? ' (' . $result->failureCode . ')' : ''),
                    ]);

                    if (! $event->exists) {
                        throw new LogicException('Payout provider event write was cancelled.');
                    }
                }

                return $result;
            });
        }, attempts: 3);

        return $recorded ?? PayoutResult::unknown('PAYOUT_RESULT_NOT_RECORDED');
    }

    private function ownerContext(AffiliatePayout $payout): ?Model
    {
        return OwnerContext::fromTypeAndId($payout->owner_type, $payout->owner_id);
    }
}
