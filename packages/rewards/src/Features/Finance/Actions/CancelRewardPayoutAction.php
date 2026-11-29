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
use Throwable;

/**
 * Cancel a payout request.
 *
 * The durable provider operation is inspected before anything moves: a
 * request WITH a bound operation is never treated as never-submitted.
 * Operations the provider may hold cancel ONLY when the provider
 * confirms the cancel through the bound executor: cancel=false,
 * unsupported, or uncertain is NOT confirmed failure — the request
 * stays with its reservation and original operation intact, and
 * reconciliation must accept legitimate late completion.
 * Submitted/confirmed rows never cancel here; post-payment correction
 * flows through the recovery workflow.
 *
 * The per-request send mutex serializes cancellation against in-flight
 * submits, reconciles, and confirmations, so a cancel can never slip
 * between a provider send and its recording.
 */
final readonly class CancelRewardPayoutAction
{
    use AsAction;

    public function handle(
        RewardPayoutRequest | string $request,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        ?CarbonInterface $decidedAt = null,
    ): RewardPayoutRequest {
        RewardPayoutGuard::findOrFail($request);

        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);
        RewardLedgerEntries::assertReason($reason);

        if ($actorType !== 'user' || ! in_array($actorRole, ['staff', 'admin'], true)) {
            throw new InvalidArgumentException('Payout cancellation requires a staff/admin user identity.');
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
            RewardPayoutRequestStatus::Requested,
            RewardPayoutRequestStatus::Approved,
            RewardPayoutRequestStatus::Unknown,
            RewardPayoutRequestStatus::Cancelling,
        ], true)) {
            throw new InvalidArgumentException('Only requested, approved, unknown, or in-flight payouts can be cancelled.');
        }

        $preAward = app(RewardAwardLockApi::class)->findAwardDecision((string) $pre->award_id);

        if ($preAward !== null && $actorId === $preAward->recipientId) {
            throw new InvalidArgumentException('Recipient-owned payout cancellation is prohibited.');
        }

        try {
            return Cache::lock('rewards:payout:' . $requestId, 30)->block(10, function () use (
                $requestId,
                $actorType,
                $actorId,
                $actorRole,
                $decided,
            ): RewardPayoutRequest {
                $plan = $this->plan($requestId);

                if ($plan === 'direct') {
                    return $this->cancelDirect($requestId, $actorType, $actorId, $actorRole, $decided);
                }

                $current = RewardPayoutRequest::query()->whereKey($requestId)->firstOrFail();

                if ($current->status !== RewardPayoutRequestStatus::Cancelling && ! $this->confirmProviderCancel($requestId)) {
                    throw new InvalidArgumentException(
                        'Refused: the provider did not confirm cancellation. The payout keeps its status and reservation; resubmit or reconcile instead.'
                    );
                }

                $row = $this->beginProviderCancellation($requestId);

                // Provider settlement outside every transaction; the durable
                // Cancelling state keeps the reservation until it completes.
                app(RewardPayoutExecutor::class)->settle(
                    RewardPayoutInstructionMapper::fromRequest($row),
                    'cancelled',
                    ['reference' => (string) ($row->provider_reference ?? $row->first_reference)]
                );

                return $this->finishCancellation($requestId, $actorType, $actorId, $actorRole, $decided);
            });
        } catch (LockTimeoutException) {
            throw new InvalidArgumentException('Another payout operation for this request is in flight; retry the cancellation.');
        }
    }

    /**
     * Inspects the durable operation under the shared locks and returns
     * the cancellation plan: direct (no provider operation exists), or
     * provider (the provider may hold the operation — its cancel must
     * confirm outside the transaction through the bound executor).
     *
     * @return 'direct'|'provider'
     */
    private function plan(string $requestId): string
    {
        return DB::transaction(function () use ($requestId): string {
            $locked = $this->lockedRequest($requestId);

            if ($locked->status === RewardPayoutRequestStatus::Cancelling) {
                return 'provider';
            }

            if (! in_array($locked->status, [
                RewardPayoutRequestStatus::Requested,
                RewardPayoutRequestStatus::Approved,
                RewardPayoutRequestStatus::Unknown,
            ], true)) {
                throw new InvalidArgumentException('Only requested, approved, or unknown payouts can be cancelled.');
            }

            return $locked->external_payout_id === null ? 'direct' : 'provider';
        });
    }

    private function confirmProviderCancel(string $requestId): bool
    {
        $row = RewardPayoutRequest::query()->whereKey($requestId)->firstOrFail();

        // Provider call outside every transaction, under the send mutex.
        try {
            return app(RewardPayoutExecutor::class)->cancel(RewardPayoutInstructionMapper::fromRequest($row)) === true;
        } catch (Throwable) {
            return false;
        }
    }

    private function cancelDirect(
        string $requestId,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        CarbonImmutable $decided,
    ): RewardPayoutRequest {
        return DB::transaction(function () use ($requestId, $actorType, $actorId, $actorRole, $decided): RewardPayoutRequest {
            $row = $this->lockedRequest($requestId);

            if (! in_array($row->status, [
                RewardPayoutRequestStatus::Requested,
                RewardPayoutRequestStatus::Approved,
                RewardPayoutRequestStatus::Unknown,
            ], true)) {
                throw new InvalidArgumentException('Only requested, approved, or unknown payouts can be cancelled.');
            }

            $this->releaseReservation($row, 'cancel', $actorType, $actorId, $actorRole, $decided);

            $row->forceFill([
                'status' => RewardPayoutRequestStatus::Cancelled,
                'cancelled_at' => $decided,
                'binding_key' => null,
            ])->save();

            return $row->refresh();
        });
    }

    private function beginProviderCancellation(string $requestId): RewardPayoutRequest
    {
        return DB::transaction(function () use ($requestId): RewardPayoutRequest {
            $row = $this->lockedRequest($requestId);

            if ($row->status === RewardPayoutRequestStatus::Cancelling) {
                return $row;
            }

            if (! in_array($row->status, [
                RewardPayoutRequestStatus::Requested,
                RewardPayoutRequestStatus::Approved,
                RewardPayoutRequestStatus::Unknown,
            ], true)) {
                throw new InvalidArgumentException('Only requested, approved, or unknown payouts can be cancelled.');
            }

            $row->forceFill(['status' => RewardPayoutRequestStatus::Cancelling])->save();

            return $row->refresh();
        });
    }

    private function finishCancellation(
        string $requestId,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        CarbonImmutable $decided,
    ): RewardPayoutRequest {
        return DB::transaction(function () use ($requestId, $actorType, $actorId, $actorRole, $decided): RewardPayoutRequest {
            $row = $this->lockedRequest($requestId);

            if ($row->status === RewardPayoutRequestStatus::Cancelled) {
                return $row;
            }

            if ($row->status !== RewardPayoutRequestStatus::Cancelling) {
                throw new InvalidArgumentException('Payout cancellation is no longer in flight.');
            }

            $this->releaseReservation($row, 'cancel', $actorType, $actorId, $actorRole, $decided);

            $row->forceFill([
                'status' => RewardPayoutRequestStatus::Cancelled,
                'cancelled_at' => $decided,
                'binding_key' => null,
            ])->save();

            return $row->refresh();
        });
    }

    private function releaseReservation(
        RewardPayoutRequest $row,
        string $terminalReason,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        CarbonImmutable $decided,
    ): void {
        $total = (int) $row->amount_minor + ((string) $row->fee_payer === 'program' ? (int) $row->fee_minor : 0);

        RewardBudgetLedger::append(
            RewardBudgetMovementKind::Release,
            RewardBudgetLedger::releaseKeyForAttempt(
                (string) $row->award_id,
                RewardBudgetLedger::attemptOf($row->evidence),
                $terminalReason
            ),
            (string) $row->program_id,
            (string) $row->currency,
            $total,
            (string) $row->award_id,
            $actorType,
            $actorId,
            $actorRole,
            $decided,
        );

        RewardBudgetLedger::assertNonNegativeLegs(
            RewardBudgetLedger::lockedBalances((string) $row->program_id, (string) $row->currency)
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
