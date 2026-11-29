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
use Throwable;

/**
 * Cancel a payout request.
 *
 * A provider-backed operation is never cancelled on a guess. The action
 * commits a durable Cancelling claim BEFORE asking the provider, then records
 * the provider-confirmed phase (CancelConfirmed) before releasing the
 * reservation and closing as Cancelled. A denied or uncertain provider
 * cancel restores the prior status with the reservation intact, so an
 * ambiguous operation is never stranded or silently released.
 *
 * Direct cancellation is only for requested/approved rows that never held a
 * provider operation. Unknown rows are always ambiguous — even without a
 * provider id — because the original send may have reached the rail. They
 * cancel only through the provider-confirmed path.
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
        RewardLedgerEntries::assertOutsideTransaction('Payout cancellation');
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
            RewardPayoutRequestStatus::Submitted,
            RewardPayoutRequestStatus::Unknown,
            RewardPayoutRequestStatus::Cancelling,
            RewardPayoutRequestStatus::CancelConfirmed,
        ], true)) {
            throw new InvalidArgumentException(
                'Only requested, approved, submitted, unknown, or in-flight payouts can be cancelled.'
            );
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
                $claim = $this->claimCancellation($requestId, $decided);

                if ($claim['plan'] === 'direct') {
                    return $this->cancelDirect($requestId, $actorType, $actorId, $actorRole, $decided);
                }

                $row = $claim['row'];

                if ($row->status === RewardPayoutRequestStatus::Cancelling) {
                    $providerConfirmed = $this->confirmProviderCancel($row);

                    if (! $providerConfirmed) {
                        $this->denyCancellation($requestId, $decided);

                        throw new InvalidArgumentException(
                            'Refused: the provider did not confirm cancellation. The payout keeps its status and reservation; resubmit or reconcile instead.'
                        );
                    }

                    $row = $this->markProviderConfirmed($requestId, $decided);
                }

                if ($row->status !== RewardPayoutRequestStatus::CancelConfirmed) {
                    throw new InvalidArgumentException('Payout cancellation is no longer in flight.');
                }

                // Provider settlement outside every transaction; the durable
                // CancelConfirmed phase keeps the reservation until the local
                // release commits exactly once.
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
     * Commits the durable cancellation claim before any provider call.
     *
     * @return array{plan: 'direct'|'provider', row: RewardPayoutRequest}
     */
    private function claimCancellation(string $requestId, CarbonImmutable $decided): array
    {
        return DB::transaction(function () use ($requestId, $decided): array {
            $row = $this->lockedRequest($requestId);

            if ($row->status === RewardPayoutRequestStatus::Cancelled) {
                throw new InvalidArgumentException('Payout is already cancelled.');
            }

            if ($row->status === RewardPayoutRequestStatus::CancelConfirmed) {
                return ['plan' => 'provider', 'row' => $row];
            }

            if ($row->status === RewardPayoutRequestStatus::Cancelling) {
                $confirmedAt = data_get($row->evidence, 'cancellation.provider_cancel_confirmed_at');

                if (is_string($confirmedAt) && $confirmedAt !== '') {
                    $row->forceFill(['status' => RewardPayoutRequestStatus::CancelConfirmed])->save();

                    return ['plan' => 'provider', 'row' => $row->refresh()];
                }

                return ['plan' => 'provider', 'row' => $row];
            }

            if (! in_array($row->status, [
                RewardPayoutRequestStatus::Requested,
                RewardPayoutRequestStatus::Approved,
                RewardPayoutRequestStatus::Submitted,
                RewardPayoutRequestStatus::Unknown,
            ], true)) {
                throw new InvalidArgumentException('Only requested, approved, submitted, or unknown payouts can be cancelled.');
            }

            if (in_array($row->status, [RewardPayoutRequestStatus::Requested, RewardPayoutRequestStatus::Approved], true)
                && $row->external_payout_id === null) {
                return ['plan' => 'direct', 'row' => $row];
            }

            $evidence = $row->evidence ?? [];
            $evidence['cancellation'] = [
                'previous_status' => $row->status->value,
                'started_at' => $decided->toIso8601String(),
                'token' => (string) Str::uuid(),
                'lease_expires_at' => RewardPayoutLease::expiresAt(CarbonImmutable::now('UTC'))->toIso8601String(),
            ];

            $row->forceFill([
                'status' => RewardPayoutRequestStatus::Cancelling,
                'evidence' => $evidence,
            ])->save();

            return ['plan' => 'provider', 'row' => $row->refresh()];
        });
    }

    private function confirmProviderCancel(RewardPayoutRequest $row): bool
    {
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

            if ($row->status === RewardPayoutRequestStatus::Cancelled) {
                return $row;
            }

            if (! in_array($row->status, [
                RewardPayoutRequestStatus::Requested,
                RewardPayoutRequestStatus::Approved,
            ], true) || $row->external_payout_id !== null) {
                throw new InvalidArgumentException('Only requested or approved payouts without a provider operation can be cancelled directly.');
            }

            $this->releaseReservation($row, 'cancel', $actorType, $actorId, $actorRole, $decided);

            $evidence = $row->evidence ?? [];
            $evidence['cancellation'] = [
                'previous_status' => $row->status->value,
                'provider_operation' => false,
                'started_at' => $decided->toIso8601String(),
                'finished_at' => $decided->toIso8601String(),
            ];

            $row->forceFill([
                'status' => RewardPayoutRequestStatus::Cancelled,
                'evidence' => $evidence,
                'cancelled_at' => $decided,
                'binding_key' => null,
            ])->save();

            return $row->refresh();
        });
    }

    private function markProviderConfirmed(string $requestId, CarbonImmutable $decided): RewardPayoutRequest
    {
        return DB::transaction(function () use ($requestId, $decided): RewardPayoutRequest {
            $row = $this->lockedRequest($requestId);

            if ($row->status === RewardPayoutRequestStatus::CancelConfirmed) {
                return $row;
            }

            if ($row->status !== RewardPayoutRequestStatus::Cancelling) {
                throw new InvalidArgumentException('Payout cancellation is no longer in flight.');
            }

            $evidence = $row->evidence ?? [];
            $evidence['cancellation'] = array_merge($evidence['cancellation'] ?? [], [
                'provider_cancel_confirmed_at' => $decided->toIso8601String(),
            ]);

            $row->forceFill([
                'status' => RewardPayoutRequestStatus::CancelConfirmed,
                'evidence' => $evidence,
            ])->save();

            return $row->refresh();
        });
    }

    private function denyCancellation(string $requestId, CarbonImmutable $decided): void
    {
        DB::transaction(function () use ($requestId, $decided): void {
            $row = $this->lockedRequest($requestId);

            if ($row->status !== RewardPayoutRequestStatus::Cancelling) {
                return;
            }

            $previous = data_get($row->evidence, 'cancellation.previous_status');
            $restored = is_string($previous) ? RewardPayoutRequestStatus::tryFrom($previous) : null;

            if (! in_array($restored, [
                RewardPayoutRequestStatus::Requested,
                RewardPayoutRequestStatus::Approved,
                RewardPayoutRequestStatus::Submitted,
                RewardPayoutRequestStatus::Unknown,
            ], true)) {
                throw new InvalidArgumentException('Payout cancellation claim lost its previous status; reconcile instead.');
            }

            $evidence = $row->evidence ?? [];
            $evidence['cancellation'] = array_merge($evidence['cancellation'] ?? [], [
                'denied_at' => $decided->toIso8601String(),
            ]);

            $row->forceFill([
                'status' => $restored,
                'evidence' => $evidence,
            ])->save();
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

            if ($row->status !== RewardPayoutRequestStatus::CancelConfirmed) {
                throw new InvalidArgumentException('Payout cancellation is no longer in flight.');
            }

            $this->releaseReservation($row, 'cancel', $actorType, $actorId, $actorRole, $decided);

            $evidence = $row->evidence ?? [];
            $evidence['cancellation'] = array_merge($evidence['cancellation'] ?? [], [
                'finished_at' => $decided->toIso8601String(),
            ]);

            $row->forceFill([
                'status' => RewardPayoutRequestStatus::Cancelled,
                'evidence' => $evidence,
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
