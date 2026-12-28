<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Actions;

use AIArmada\CommerceSupport\Support\CanonicalJson;
use AIArmada\Rewards\Contracts\RewardPayoutExecutor;
use AIArmada\Rewards\Data\RewardPayoutInstruction;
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
use RuntimeException;

/**
 * Independent operator confirmation of a submitted payout.
 *
 * The confirmer must be a staff/admin user who is neither the recipient
 * nor the original requester, and must present the bank/provider transfer
 * evidence (reference + transfer date). Confirmation settles BOTH
 * ledgers through the bound executor (provider completed) plus the
 * budget spend; the budget invariant is asserted before the stamp.
 *
 * The per-request send mutex serializes confirmation against in-flight
 * submits, cancels, and reconciles for the same request. The confirmation
 * attempt, frozen payout instruction, actor, bank reference, and transfer
 * evidence are persisted with the durable token before the provider call.
 * A recovery retry must present that exact attempt and settles the frozen
 * instruction, never mutable current terms.
 */
final readonly class ConfirmRewardPayoutAction
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $transferEvidence
     */
    public function handle(
        RewardPayoutRequest | string $request,
        array $transferEvidence,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        ?CarbonInterface $decidedAt = null,
    ): RewardPayoutRequest {
        RewardLedgerEntries::assertOutsideTransaction('Payout confirmation');
        RewardPayoutGuard::findOrFail($request);

        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);

        if ($actorType !== 'user' || ! in_array($actorRole, ['staff', 'admin'], true)) {
            throw new InvalidArgumentException('Payout confirmation requires a staff/admin user identity.');
        }

        $reference = $transferEvidence['bank_reference'] ?? null;
        $bankReference = is_string($reference) ? mb_trim($reference) : '';

        if ($bankReference === '' || mb_strlen($bankReference) > 191) {
            throw new InvalidArgumentException('Transfer evidence must carry a bank_reference of 1..191 characters.');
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
            RewardPayoutRequestStatus::Submitted,
            RewardPayoutRequestStatus::Confirming,
            RewardPayoutRequestStatus::Confirmed,
        ], true)) {
            throw new InvalidArgumentException('Only submitted or in-flight payouts can be confirmed.');
        }

        try {
            return Cache::lock('rewards:payout:' . $requestId, 30)->block(10, function () use (
                $requestId,
                $transferEvidence,
                $bankReference,
                $actorType,
                $actorId,
                $actorRole,
                $decided,
            ): RewardPayoutRequest {
                $row = $this->beginConfirmation(
                    $requestId,
                    $transferEvidence,
                    $bankReference,
                    $actorType,
                    $actorId,
                    $actorRole,
                    $decided,
                );

                if ($row->status === RewardPayoutRequestStatus::Confirmed) {
                    return $row;
                }

                $confirmation = $this->confirmationOf($row);

                app(RewardPayoutExecutor::class)->settle(
                    RewardPayoutInstruction::fromSnapshot($confirmation['terms']),
                    'completed',
                    ['reference' => $confirmation['bank_reference'], 'status' => 'manual-confirmed']
                );

                return $this->finishConfirmation(
                    $requestId,
                    (string) $confirmation['token'],
                    $decided,
                );
            });
        } catch (LockTimeoutException) {
            throw new InvalidArgumentException('Another payout operation for this request is in flight; retry the confirmation.');
        }
    }

    /**
     * @param  array<string, mixed>  $transferEvidence
     */
    private function beginConfirmation(
        string $requestId,
        array $transferEvidence,
        string $bankReference,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        CarbonImmutable $decided,
    ): RewardPayoutRequest {
        return DB::transaction(function () use (
            $requestId,
            $transferEvidence,
            $bankReference,
            $actorType,
            $actorId,
            $actorRole,
            $decided,
        ): RewardPayoutRequest {
            $pre = RewardPayoutRequest::query()->whereKey($requestId)->firstOrFail();

            $award = app(RewardAwardLockApi::class)->findAwardDecision((string) $pre->award_id, lock: true);

            if ($award === null) {
                throw new InvalidArgumentException('Unknown reward award.');
            }

            $locked = RewardPayoutRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();

            if ((string) $locked->award_id !== $award->id) {
                throw new InvalidArgumentException('Payout award binding is incoherent.');
            }

            if ($actorId === $award->recipientId) {
                throw new InvalidArgumentException('Recipient-owned payout confirmation is prohibited.');
            }

            if ($actorId === (string) $locked->requested_by_id) {
                throw new InvalidArgumentException('Payout confirmation requires a confirmer independent of the requester.');
            }

            if ($locked->status === RewardPayoutRequestStatus::Confirmed
                && ! is_array($locked->evidence['confirmation'] ?? null)
            ) {
                if ($locked->provider_reference === null
                    || (string) $locked->provider_reference !== $bankReference
                ) {
                    throw new InvalidArgumentException('Payout is already confirmed without a durable confirmation attempt; the bank reference does not match the recorded provider reference.');
                }

                return $locked;
            }

            if ($locked->external_payout_id === null) {
                throw new InvalidArgumentException('Submitted payout carries no provider operation; refusing blind confirmation.');
            }

            if (in_array($locked->status, [RewardPayoutRequestStatus::Confirming, RewardPayoutRequestStatus::Confirmed], true)) {
                $confirmation = $this->confirmationOf($locked);
                $this->assertExactReplay($confirmation, $transferEvidence, $bankReference, $actorType, $actorId, $actorRole);
                $this->assertFrozenTerms($locked, $confirmation['terms']);

                return $locked;
            }

            if ($locked->status !== RewardPayoutRequestStatus::Submitted) {
                throw new InvalidArgumentException('Only submitted payouts can be confirmed.');
            }

            $total = (int) $locked->amount_minor + ((string) $locked->fee_payer === 'program' ? (int) $locked->fee_minor : 0);

            $balances = RewardBudgetLedger::lockedBalances((string) $locked->program_id, (string) $locked->currency);

            if ($balances['reserved'] < $total) {
                throw new InvalidArgumentException('Payout reservation is missing; refusing to confirm.');
            }

            $evidence = $locked->evidence ?? [];
            $evidence['confirmation'] = [
                'token' => (string) Str::uuid(),
                'started_at' => $decided->toIso8601String(),
                'lease_expires_at' => RewardPayoutLease::expiresAt(CarbonImmutable::now('UTC'))->toIso8601String(),
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'actor_role' => $actorRole,
                'bank_reference' => $bankReference,
                'transfer' => $transferEvidence,
                'terms' => RewardPayoutInstructionMapper::fromRequest($locked)->toSnapshot(),
            ];

            if (! $locked->forceFill([
                'status' => RewardPayoutRequestStatus::Confirming,
                'evidence' => $evidence,
            ])->save()) {
                throw new RuntimeException('Reward payout persistence was cancelled.');
            }

            return $locked->refresh();
        });
    }

    private function finishConfirmation(
        string $requestId,
        string $confirmationToken,
        CarbonImmutable $decided,
    ): RewardPayoutRequest {
        return DB::transaction(function () use ($requestId, $confirmationToken, $decided): RewardPayoutRequest {
            $pre = RewardPayoutRequest::query()->whereKey($requestId)->firstOrFail();

            app(RewardAwardLockApi::class)->lockScopedAward((string) $pre->award_id);

            $locked = RewardPayoutRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();

            if ($locked->status === RewardPayoutRequestStatus::Confirmed) {
                return $locked;
            }

            if ($locked->status !== RewardPayoutRequestStatus::Confirming) {
                throw new InvalidArgumentException('Payout confirmation is no longer in flight.');
            }

            $confirmation = $this->confirmationOf($locked);

            if ($confirmationToken === '' || ! hash_equals((string) $confirmation['token'], $confirmationToken)) {
                throw new InvalidArgumentException('Payout confirmation was superseded by a newer attempt; refusing the stale settlement.');
            }

            $this->assertFrozenTerms($locked, $confirmation['terms']);

            $total = (int) $locked->amount_minor + ((string) $locked->fee_payer === 'program' ? (int) $locked->fee_minor : 0);
            $programId = (string) $locked->program_id;
            $currency = (string) $locked->currency;

            $balances = RewardBudgetLedger::lockedBalances($programId, $currency);

            if ($balances['reserved'] < $total) {
                throw new InvalidArgumentException('Payout reservation is missing; refusing to confirm.');
            }

            RewardBudgetLedger::append(
                RewardBudgetMovementKind::Spend,
                "spend:{$locked->award_id}",
                $programId,
                $currency,
                $total,
                (string) $locked->award_id,
                (string) $confirmation['actor_type'],
                $confirmation['actor_id'],
                (string) $confirmation['actor_role'],
                $decided,
            );

            RewardBudgetLedger::append(
                RewardBudgetMovementKind::Release,
                "release:{$locked->award_id}:spent",
                $programId,
                $currency,
                $total,
                (string) $locked->award_id,
                (string) $confirmation['actor_type'],
                $confirmation['actor_id'],
                (string) $confirmation['actor_role'],
                $decided,
            );

            RewardBudgetLedger::assertNonNegativeLegs(
                RewardBudgetLedger::lockedBalances($programId, $currency)
            );

            $evidence = $locked->evidence ?? [];
            $evidence['transfer'] = $confirmation['transfer'];
            $evidence['confirmation']['finished_at'] = $decided->toIso8601String();

            if (! $locked->forceFill([
                'status' => RewardPayoutRequestStatus::Confirmed,
                'provider_reference' => (string) $confirmation['bank_reference'],
                'evidence' => $evidence,
                'confirmed_by' => $confirmation['actor_id'],
                'confirmed_at' => CarbonImmutable::parse((string) $confirmation['started_at'])->setTimezone('UTC'),
            ])->save()) {
                throw new RuntimeException('Reward payout persistence was cancelled.');
            }

            return $locked->refresh();
        });
    }

    /**
     * @return array{
     *     token: string,
     *     started_at: string,
     *     lease_expires_at: string,
     *     actor_type: string,
     *     actor_id: string|null,
     *     actor_role: string,
     *     bank_reference: string,
     *     transfer: array<string, mixed>,
     *     terms: array<string, mixed>
     * }
     */
    private function confirmationOf(RewardPayoutRequest $request): array
    {
        $confirmation = $request->evidence['confirmation'] ?? null;

        if (! is_array($confirmation)
            || ! is_string($confirmation['token'] ?? null)
            || ! is_string($confirmation['started_at'] ?? null)
            || ! is_string($confirmation['lease_expires_at'] ?? null)
            || ! is_string($confirmation['actor_type'] ?? null)
            || ! is_string($confirmation['actor_role'] ?? null)
            || ! is_string($confirmation['bank_reference'] ?? null)
            || ! is_array($confirmation['transfer'] ?? null)
            || ! is_array($confirmation['terms'] ?? null)
            || (($confirmation['actor_id'] ?? null) !== null && ! is_string($confirmation['actor_id']))
        ) {
            throw new InvalidArgumentException('Payout confirmation is in flight without a durable confirmation attempt; refusing recovery.');
        }

        return [
            'token' => $confirmation['token'],
            'started_at' => $confirmation['started_at'],
            'lease_expires_at' => $confirmation['lease_expires_at'],
            'actor_type' => $confirmation['actor_type'],
            'actor_id' => $confirmation['actor_id'] ?? null,
            'actor_role' => $confirmation['actor_role'],
            'bank_reference' => $confirmation['bank_reference'],
            'transfer' => $confirmation['transfer'],
            'terms' => $confirmation['terms'],
        ];
    }

    /**
     * @param  array<string, mixed>  $confirmation
     * @param  array<string, mixed>  $transferEvidence
     */
    private function assertExactReplay(
        array $confirmation,
        array $transferEvidence,
        string $bankReference,
        string $actorType,
        ?string $actorId,
        string $actorRole,
    ): void {
        if ($confirmation['bank_reference'] !== $bankReference
            || CanonicalJson::normalize($confirmation['transfer']) !== CanonicalJson::normalize($transferEvidence)
            || $confirmation['actor_type'] !== $actorType
            || $confirmation['actor_id'] !== $actorId
            || $confirmation['actor_role'] !== $actorRole
        ) {
            throw new InvalidArgumentException('Payout confirmation replay does not match the authorized confirmation attempt; refusing the change.');
        }
    }

    /**
     * @param  array<string, mixed>  $terms
     */
    private function assertFrozenTerms(RewardPayoutRequest $request, array $terms): void
    {
        $current = RewardPayoutInstructionMapper::fromRequest($request)->toSnapshot();

        foreach ([
            'id', 'awardId', 'programId', 'currency', 'amountMinor',
            'feeMinor', 'feePayer', 'operationKey',
        ] as $key) {
            if (($current[$key] ?? null) !== ($terms[$key] ?? null)) {
                throw new InvalidArgumentException(
                    'Payout ledger terms drifted from the frozen confirmation snapshot; refusing recovery.'
                );
            }
        }
    }
}
