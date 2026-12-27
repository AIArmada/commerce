<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Actions;

use AIArmada\Rewards\Contracts\RewardPayoutExecutor;
use AIArmada\Rewards\Enums\RewardBudgetMovementKind;
use AIArmada\Rewards\Enums\RewardPayoutRequestStatus;
use AIArmada\Rewards\Features\Entitlements\Api\RewardAwardLockApi;
use AIArmada\Rewards\Features\Finance\Models\RewardPayoutRequest;
use AIArmada\Rewards\Features\Finance\Persistence\RewardBudgetLedger;
use AIArmada\Rewards\Features\Finance\Persistence\RewardPayoutGuard;
use AIArmada\Rewards\Features\Finance\Queries\RewardPayoutInstructionMapper;
use AIArmada\Rewards\Features\Finance\Support\RewardPayoutLease;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Reconcile an unknown, submitted, or stuck in-flight payout.
 *
 * The action first commits a durable Reconciling claim, then queries the
 * provider outside every transaction. A Submitting or Confirming row may be
 * claimed only after its durable REAL-TIME operation lease expires; the
 * lease permits the query, never a finding that the send was absent. The
 * claim blocks cancel/confirm/reversal while the provider result is recorded.
 * A non-definitive provider string restores the claimed operation state, so
 * a later outcome reuses the same operation identity and reservation.
 */
final readonly class ReconcileRewardPayoutAction
{
    use AsAction;

    public function handle(
        RewardPayoutRequest | string $request,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        ?CarbonInterface $decidedAt = null,
    ): RewardPayoutRequest {
        RewardLedgerEntries::assertOutsideTransaction('Payout reconciliation');
        RewardPayoutGuard::findOrFail($request);

        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);

        if ($actorType !== 'user' || ! in_array($actorRole, ['staff', 'admin'], true)) {
            throw new InvalidArgumentException('Payout reconciliation requires a staff/admin user identity.');
        }

        $requestId = $request instanceof RewardPayoutRequest ? (string) $request->getKey() : $request;
        $now = CarbonImmutable::now('UTC');
        $decided = $decidedAt === null
            ? $now
            : CarbonImmutable::parse($decidedAt)->setTimezone('UTC');

        $pre = RewardPayoutRequest::query()->whereKey($requestId)->first();

        if (! $pre instanceof RewardPayoutRequest) {
            throw new InvalidArgumentException('Unknown reward payout request.');
        }

        if (! in_array($pre->status, [
            RewardPayoutRequestStatus::Unknown,
            RewardPayoutRequestStatus::Submitted,
            RewardPayoutRequestStatus::Submitting,
            RewardPayoutRequestStatus::Confirming,
            RewardPayoutRequestStatus::Reconciling,
        ], true)) {
            throw new InvalidArgumentException('Only unknown, submitted, or in-flight payouts can be reconciled.');
        }

        $preAward = app(RewardAwardLockApi::class)->findAwardDecision((string) $pre->award_id);

        if ($preAward !== null && $actorId === $preAward->recipientId) {
            throw new InvalidArgumentException('Recipient-owned payout reconciliation is prohibited.');
        }

        if ($pre->status === RewardPayoutRequestStatus::Submitting
            && ($pre->evidence['submission_started_at'] ?? null) === null) {
            throw new InvalidArgumentException('Payout carries no durable submission attempt; refusing to reconcile an unsent request.');
        }

        if ($pre->status === RewardPayoutRequestStatus::Submitting
            && RewardPayoutLease::isActive($pre->evidence, 'submission_lease_expires_at', $now)) {
            throw new InvalidArgumentException('Payout send is still inside its operation lease; retry reconciliation after the lease expires.');
        }

        if ($pre->status === RewardPayoutRequestStatus::Confirming
            && RewardPayoutLease::isActive($pre->evidence, 'confirmation.lease_expires_at', $now)) {
            throw new InvalidArgumentException('Payout confirmation is still inside its operation lease; retry reconciliation after the lease expires.');
        }

        try {
            return Cache::lock('rewards:payout:' . $requestId, 30)->block(10, function () use (
                $requestId,
                $actorType,
                $actorId,
                $actorRole,
                $decided,
            ): RewardPayoutRequest {
                $claim = $this->claimReconciliation($requestId, $decided);
                $token = (string) data_get($claim->evidence, 'reconciliation.token', '');

                $status = app(RewardPayoutExecutor::class)->status(RewardPayoutInstructionMapper::fromRequest($claim));
                $status = mb_strtolower(mb_trim($status));

                if (in_array($status, ['completed', 'complete', 'paid', 'succeeded', 'success'], true)) {
                    $this->settlePackage($claim, 'completed');
                } elseif (in_array($status, ['failed', 'failure', 'cancelled', 'canceled', 'rejected', 'declined'], true)) {
                    $this->settlePackage($claim, 'failed');
                }

                return $this->apply($requestId, $token, $status, $actorType, $actorId, $actorRole, $decided);
            });
        } catch (LockTimeoutException) {
            throw new InvalidArgumentException('Another payout operation for this request is in flight; retry the reconciliation.');
        }
    }

    /**
     * Commits the durable settle claim. A stuck Submitting/Confirming row is
     * claimable only after the original operation lease expires.
     */
    private function claimReconciliation(string $requestId, CarbonImmutable $decided): RewardPayoutRequest
    {
        return DB::transaction(function () use ($requestId, $decided): RewardPayoutRequest {
            $row = $this->lockedRequest($requestId);

            if ($row->status === RewardPayoutRequestStatus::Reconciling) {
                return $row;
            }

            if (! in_array($row->status, [
                RewardPayoutRequestStatus::Unknown,
                RewardPayoutRequestStatus::Submitted,
                RewardPayoutRequestStatus::Submitting,
                RewardPayoutRequestStatus::Confirming,
            ], true)) {
                throw new InvalidArgumentException('Only unknown, submitted, or in-flight payouts can be reconciled.');
            }

            $now = CarbonImmutable::now('UTC');

            if ($row->status === RewardPayoutRequestStatus::Submitting
                && RewardPayoutLease::isActive($row->evidence, 'submission_lease_expires_at', $now)) {
                throw new InvalidArgumentException('Payout send is still inside its operation lease; retry reconciliation after the lease expires.');
            }

            if ($row->status === RewardPayoutRequestStatus::Confirming
                && RewardPayoutLease::isActive($row->evidence, 'confirmation.lease_expires_at', $now)) {
                throw new InvalidArgumentException('Payout confirmation is still inside its operation lease; retry reconciliation after the lease expires.');
            }

            $evidence = $row->evidence ?? [];
            $evidence['reconciliation'] = [
                'previous_status' => $row->status->value,
                'started_at' => $decided->toIso8601String(),
                'token' => (string) Str::uuid(),
                'lease_expires_at' => RewardPayoutLease::expiresAt($now)->toIso8601String(),
            ];

            $row->forceFill([
                'status' => RewardPayoutRequestStatus::Reconciling,
                'evidence' => $evidence,
            ])->save();

            return $row->refresh();
        });
    }

    private function apply(
        string $requestId,
        string $reconciliationToken,
        string $status,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        CarbonImmutable $decided,
    ): RewardPayoutRequest {
        return DB::transaction(function () use (
            $requestId,
            $reconciliationToken,
            $status,
            $actorType,
            $actorId,
            $actorRole,
            $decided,
        ): RewardPayoutRequest {
            $row = $this->lockedRequest($requestId);

            if ($row->status !== RewardPayoutRequestStatus::Reconciling) {
                return $row;
            }

            $currentToken = (string) data_get($row->evidence, 'reconciliation.token', '');

            if ($reconciliationToken === '' || ! hash_equals($reconciliationToken, $currentToken)) {
                throw new InvalidArgumentException('Payout reconciliation was superseded by a newer claim; refusing the stale provider result.');
            }

            $total = (int) $row->amount_minor + ((string) $row->fee_payer === 'program' ? (int) $row->fee_minor : 0);
            $programId = (string) $row->program_id;
            $currency = (string) $row->currency;

            if (in_array($status, ['completed', 'complete', 'paid', 'succeeded', 'success'], true)) {
                RewardBudgetLedger::append(
                    RewardBudgetMovementKind::Spend,
                    "spend:{$row->award_id}",
                    $programId,
                    $currency,
                    $total,
                    (string) $row->award_id,
                    $actorType,
                    $actorId,
                    $actorRole,
                    $decided,
                );

                RewardBudgetLedger::append(
                    RewardBudgetMovementKind::Release,
                    "release:{$row->award_id}:spent",
                    $programId,
                    $currency,
                    $total,
                    (string) $row->award_id,
                    $actorType,
                    $actorId,
                    $actorRole,
                    $decided,
                );

                RewardBudgetLedger::assertNonNegativeLegs(
                    RewardBudgetLedger::lockedBalances($programId, $currency)
                );

                $evidence = $row->evidence ?? [];
                $evidence['reconciliation']['provider_status'] = $status;
                $evidence['reconciliation']['finished_at'] = $decided->toIso8601String();

                $row->forceFill([
                    'status' => RewardPayoutRequestStatus::Confirmed,
                    'failure_code' => null,
                    'evidence' => $evidence,
                    'confirmed_by' => $actorId,
                    'submitted_at' => $row->submitted_at ?? $decided,
                    'confirmed_at' => $decided,
                ])->save();

                return $row->refresh();
            }

            if (in_array($status, ['failed', 'failure', 'cancelled', 'canceled', 'rejected', 'declined'], true)) {
                $attempt = RewardBudgetLedger::attemptOf($row->evidence);

                RewardBudgetLedger::append(
                    RewardBudgetMovementKind::Release,
                    RewardBudgetLedger::releaseKeyForAttempt(
                        (string) $row->award_id,
                        $attempt,
                        'reconciled-failure'
                    ),
                    $programId,
                    $currency,
                    $total,
                    (string) $row->award_id,
                    $actorType,
                    $actorId,
                    $actorRole,
                    $decided,
                );

                RewardBudgetLedger::assertNonNegativeLegs(
                    RewardBudgetLedger::lockedBalances($programId, $currency)
                );

                $evidence = $row->evidence ?? [];
                $evidence['reconciliation']['provider_status'] = $status;
                $evidence['reconciliation']['finished_at'] = $decided->toIso8601String();

                $fill = [
                    'status' => RewardPayoutRequestStatus::Failed,
                    'failure_code' => 'PROVIDER_RECONCILED_' . $status,
                    'evidence' => $evidence,
                ];

                if ($attempt <= 1) {
                    $fill['failed_at'] = $decided;
                } else {
                    $refailures = $evidence['refailures'] ?? [];
                    $refailures[] = [
                        'at' => $decided->toIso8601String(),
                        'attempt' => $attempt,
                        'code' => 'PROVIDER_RECONCILED_' . $status,
                    ];
                    $evidence['refailures'] = $refailures;
                    $fill['evidence'] = $evidence;
                }

                $row->forceFill($fill)->save();

                return $row->refresh();
            }

            $evidence = $row->evidence ?? [];
            $evidence['last_reconciled_at'] = $decided->toIso8601String();
            $evidence['last_provider_status'] = $status;
            $evidence['reconciliation']['provider_status'] = $status;
            $evidence['reconciliation']['finished_at'] = $decided->toIso8601String();

            $row->forceFill([
                'status' => $this->unresolvedStatus($row, $status),
                'evidence' => $evidence,
            ])->save();

            return $row->refresh();
        });
    }

    /**
     * A lease only permits asking the provider; it never proves the original
     * send is absent. Non-definitive provider strings therefore restore the
     * durable operation state instead of demoting every unknown string.
     */
    private function unresolvedStatus(RewardPayoutRequest $row, string $status): RewardPayoutRequestStatus
    {
        if (in_array($status, ['submitted', 'pending', 'processing', 'in_progress'], true)) {
            return RewardPayoutRequestStatus::Submitted;
        }

        if ($status === 'unknown') {
            return RewardPayoutRequestStatus::Unknown;
        }

        $previous = data_get($row->evidence, 'reconciliation.previous_status');
        $restored = is_string($previous) ? RewardPayoutRequestStatus::tryFrom($previous) : null;

        return in_array($restored, [
            RewardPayoutRequestStatus::Submitting,
            RewardPayoutRequestStatus::Confirming,
            RewardPayoutRequestStatus::Submitted,
            RewardPayoutRequestStatus::Unknown,
        ], true) ? $restored : $row->status;
    }

    /**
     * Settles the provider ledger through the bound executor: completing
     * records provider completion, failing records provider failure. The
     * executor records the outcome core passes in; core only stamps what
     * the provider outcome proves. The stable request/operation identity
     * makes a resumed settlement safe.
     */
    private function settlePackage(RewardPayoutRequest $row, string $externalStatus): void
    {
        app(RewardPayoutExecutor::class)->settle(
            RewardPayoutInstructionMapper::fromRequest($row),
            $externalStatus,
            ['reference' => (string) ($row->provider_reference ?? $row->first_reference)]
        );
    }

    /**
     * Locks the award, request, and funding rows in the shared
     * cross-domain order and returns the locked request.
     */
    private function lockedRequest(string $requestId): RewardPayoutRequest
    {
        $pre = RewardPayoutRequest::query()->whereKey($requestId)->firstOrFail();

        app(RewardAwardLockApi::class)->lockScopedAward((string) $pre->award_id);

        $row = RewardPayoutRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();

        RewardBudgetLedger::lockFunding((string) $row->program_id, (string) $row->currency);

        return $row;
    }
}
