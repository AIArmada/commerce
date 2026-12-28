<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Actions;

use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardPayoutRequestStatus;
use AIArmada\Rewards\Enums\RewardRecoveryKind;
use AIArmada\Rewards\Features\Benefits\Api\RewardBenefitRecoveryApi;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Persistence\RewardAwardGuard;
use AIArmada\Rewards\Features\Finance\Api\RewardPayoutQueryApi;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Post-fulfillment reversal connector for cash and benefit awards.
 *
 * Open payout operations cancel or reconcile BEFORE reversal: requested,
 * approved, submitted, and unknown requests refuse — the operator drives
 * them terminal through the payout actions first. Cancelled/failed
 * requests (reservation already released) reverse plainly. Confirmed
 * payouts open a receivable recovery and then reverse; the original
 * fulfillment stays immutable and no money is pretended back.
 *
 * Benefit grants must be terminal (revoked/expired/consumed) before
 * reversal: reserved/issued grants refuse so the operator cancels,
 * revokes-unused, or confirms use first. Consumed grants open a dispute
 * recovery per grant and then reverse. An approved cash award whose
 * payout is already confirmed is reversible as paid value already
 * moved. Points/recognition/badge awards delegate straight to the award
 * transition (point settlement handles clawback, expiry evidence, and
 * consumed-value disputes; badge grants are revoked).
 *
 * @return array{award: RewardAward, recovery_ids: list<string>}
 */
final readonly class ReverseRewardFulfillmentAction
{
    use AsAction;

    /**
     * @param  array<string, mixed>|null  $evidence
     * @return array{award: RewardAward, recovery_ids: list<string>}
     */
    public function handle(
        RewardAward | string $award,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        ?array $evidence = null,
        ?CarbonInterface $decidedAt = null,
    ): array {
        RewardAwardGuard::findAwardOrFail($award);

        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);
        RewardLedgerEntries::assertReason($reason);

        if (! in_array($actorRole, ['staff', 'admin', 'system'], true)) {
            throw new InvalidArgumentException('Fulfillment reversal requires a staff/admin/system identity.');
        }

        $awardId = $award instanceof RewardAward ? (string) $award->getKey() : $award;
        $decided = $decidedAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($decidedAt)->setTimezone('UTC');

        return DB::transaction(function () use (
            $awardId,
            $actorType,
            $actorId,
            $actorRole,
            $reason,
            $evidence,
            $decided,
        ): array {
            $locked = RewardAward::query()->whereKey($awardId)->lockForUpdate()->first();

            if (! $locked instanceof RewardAward) {
                throw new InvalidArgumentException('Unknown reward award.');
            }

            $this->assertReversible($locked);

            $recoveryIds = [];

            if ($locked->component === RewardComponent::Cash) {
                $recoveryIds = $this->prepareCashReversal($locked, $actorType, $actorId, $actorRole, $reason, $decided);
            }

            if ($locked->component === RewardComponent::Benefit) {
                $recoveryIds = $this->prepareBenefitReversal($locked, $actorType, $actorId, $actorRole, $reason, $decided);
            }

            $transitionEvidence = array_merge($evidence ?? [], ['reversal_prepared' => true], $recoveryIds === [] ? [] : ['recovery_ids' => $recoveryIds]);

            $reversed = app(TransitionRewardAwardAction::class)->handle(
                $locked,
                RewardAwardStatus::Reversed,
                $actorType,
                $actorId,
                $actorRole,
                $reason,
                $transitionEvidence,
                null,
                $decided,
            );

            return ['award' => $reversed, 'recovery_ids' => $recoveryIds];
        });
    }

    private function assertReversible(RewardAward $award): void
    {
        if ($award->status === RewardAwardStatus::Fulfilled) {
            return;
        }

        if ($award->status === RewardAwardStatus::Approved && $award->component === RewardComponent::Cash) {
            $request = app(RewardPayoutQueryApi::class)->forAward((string) $award->getKey());

            if ($request !== null
                && $request->status === RewardPayoutRequestStatus::Confirmed->value
                && $request->hasConfirmation
            ) {
                return;
            }
        }

        throw new InvalidArgumentException('Fulfillment reversal requires a fulfilled award.');
    }

    /**
     * @return list<string>
     */
    private function prepareCashReversal(
        RewardAward $award,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        CarbonImmutable $decided,
    ): array {
        $request = app(RewardPayoutQueryApi::class)->forAward((string) $award->getKey(), lock: true);

        if ($request === null) {
            throw new InvalidArgumentException('Cash reversal requires the payout request; refusing blind reversal.');
        }

        if (in_array($request->status, [
            RewardPayoutRequestStatus::Requested->value,
            RewardPayoutRequestStatus::Approved->value,
            RewardPayoutRequestStatus::Submitting->value,
            RewardPayoutRequestStatus::Submitted->value,
            RewardPayoutRequestStatus::Confirming->value,
            RewardPayoutRequestStatus::Cancelling->value,
            RewardPayoutRequestStatus::CancelConfirmed->value,
            RewardPayoutRequestStatus::Reconciling->value,
            RewardPayoutRequestStatus::Unknown->value,
        ], true)) {
            throw new InvalidArgumentException(
                'Cash reversal refuses while the payout is [' . $request->status . ']; cancel or reconcile it first.'
            );
        }

        if (in_array($request->status, [
            RewardPayoutRequestStatus::Cancelled->value,
            RewardPayoutRequestStatus::Failed->value,
        ], true)) {
            return [];
        }

        $recovery = OpenRewardRecoveryAction::run(
            $award,
            RewardRecoveryKind::Receivable,
            $request->id,
            null,
            $request->amountMinor,
            $request->currency,
            null,
            null,
            $actorType,
            $actorId,
            $actorRole,
            $reason,
            ['source' => 'post-payment-reversal'],
            $decided,
        );

        return [(string) $recovery->getKey()];
    }

    /**
     * @return list<string>
     */
    private function prepareBenefitReversal(
        RewardAward $award,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        CarbonImmutable $decided,
    ): array {
        $grants = app(RewardBenefitRecoveryApi::class)->consumedGrantsForReversal((string) $award->getKey());
        $recoveryIds = [];

        foreach ($grants as $grant) {
            $recovery = OpenRewardRecoveryAction::run(
                $award,
                RewardRecoveryKind::Dispute,
                null,
                $grant->id,
                null,
                null,
                null,
                null,
                $actorType,
                $actorId,
                $actorRole,
                $reason,
                ['source' => 'consumed-benefit-reversal', 'benefit_key' => $grant->benefitKey],
                $decided,
            );

            $recoveryIds[] = (string) $recovery->getKey();
        }

        return $recoveryIds;
    }
}
