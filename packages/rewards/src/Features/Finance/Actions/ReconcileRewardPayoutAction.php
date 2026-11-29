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
use AIArmada\Rewards\Support\RewardLedgerEntries;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Reconcile an unknown or submitted payout against the provider.
 *
 * The provider query runs outside any transaction, under the affiliate
 * send mutex. A legitimate late completion settles BOTH ledgers through
 * the canonical package transition (payout completed, backing
 * provider completion) plus the app spend; a confirmed provider failure or
 * cancellation fails both ledgers and releases the attempt's
 * reservation; anything else keeps the request with the original
 * operation and payee intact. No new operation is ever created here and
 * no money is released while the old operation may still succeed.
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
        RewardPayoutGuard::findOrFail($request);

        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);

        if ($actorType !== 'user' || ! in_array($actorRole, ['staff', 'admin'], true)) {
            throw new InvalidArgumentException('Payout reconciliation requires a staff/admin user identity.');
        }

        $requestId = $request instanceof RewardPayoutRequest ? (string) $request->getKey() : $request;
        $decided = $decidedAt === null
            ? CarbonImmutable::now('UTC')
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
        ], true)) {
            throw new InvalidArgumentException('Only unknown, submitted, or in-flight payouts can be reconciled.');
        }

        if ($pre->external_payout_id === null && $pre->status !== RewardPayoutRequestStatus::Submitting) {
            throw new InvalidArgumentException('Payout carries no provider operation; submit it first.');
        }

        if ($pre->status === RewardPayoutRequestStatus::Submitting
            && ! is_string($pre->evidence['submission_started_at'] ?? null)) {
            throw new InvalidArgumentException('Payout carries no durable submission attempt; refusing to reconcile an unsent request.');
        }

        try {
            return Cache::lock('rewards:payout:' . $requestId, 30)->block(10, function () use (
                $requestId,
                $actorType,
                $actorId,
                $actorRole,
                $decided,
            ): RewardPayoutRequest {
                $gated = DB::transaction(fn (): RewardPayoutRequest => $this->lockedRequest($requestId));

                // Provider query and provider-ledger settlement run outside
                // every transaction, under the send mutex. A later DB failure
                // leaves the durable status untouched and reconciliation
                // replays the idempotent settlement.
                $status = app(RewardPayoutExecutor::class)->status(RewardPayoutInstructionMapper::fromRequest($gated));
                $status = mb_strtolower(mb_trim($status));

                if (in_array($status, ['completed', 'complete', 'paid', 'succeeded', 'success'], true)) {
                    $this->settlePackage($gated, 'completed');
                } elseif (in_array($status, ['failed', 'failure', 'cancelled', 'canceled', 'rejected', 'declined'], true)) {
                    $this->settlePackage($gated, 'failed');
                }

                return $this->apply($requestId, $status, $actorType, $actorId, $actorRole, $decided);
            });
        } catch (LockTimeoutException) {
            throw new InvalidArgumentException('Another payout operation for this request is in flight; retry the reconciliation.');
        }
    }

    private function apply(
        string $requestId,
        string $status,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        CarbonImmutable $decided,
    ): RewardPayoutRequest {
        return DB::transaction(function () use (
            $requestId,
            $status,
            $actorType,
            $actorId,
            $actorRole,
            $decided,
        ): RewardPayoutRequest {
            $row = $this->lockedRequest($requestId);

            if (! in_array($row->status, [
                RewardPayoutRequestStatus::Unknown,
                RewardPayoutRequestStatus::Submitted,
                RewardPayoutRequestStatus::Submitting,
                RewardPayoutRequestStatus::Confirming,
            ], true)) {
                return $row;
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

                $row->forceFill([
                    'status' => RewardPayoutRequestStatus::Confirmed,
                    'failure_code' => null,
                    'confirmed_by' => $actorId,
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

                $fill = [
                    'status' => RewardPayoutRequestStatus::Failed,
                    'failure_code' => 'PROVIDER_RECONCILED_' . $status,
                ];

                if ($attempt <= 1) {
                    $fill['failed_at'] = $decided;
                } else {
                    $evidence = $row->evidence ?? [];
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

            $fill = [
                'status' => in_array($status, ['submitted', 'pending', 'processing', 'in_progress'], true)
                    ? RewardPayoutRequestStatus::Submitted
                    : RewardPayoutRequestStatus::Unknown,
                'evidence' => $evidence,
            ];

            $row->forceFill($fill)->save();

            return $row->refresh();
        });
    }

    /**
     * Settles the provider ledger through the bound executor: completing
     * records provider completion, failing records provider failure. The
     * executor records the outcome core passes in; core only stamps what
     * the provider outcome proves.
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
