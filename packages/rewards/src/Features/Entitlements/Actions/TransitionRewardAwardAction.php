<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Actions;

use AIArmada\Rewards\Contracts\RewardBenefitCatalog;
use AIArmada\Rewards\Contracts\RewardFinancialReadinessChecker;
use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Contracts\RewardPreviewEvaluator;
use AIArmada\Rewards\Contracts\RewardReservationResolver;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardPreviewContext;
use AIArmada\Rewards\Data\RewardPreviewDecision;
use AIArmada\Rewards\Data\RewardPreviewFixture;
use AIArmada\Rewards\Data\RewardPreviewReason;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Data\RewardSourceFact;
use AIArmada\Rewards\Data\RewardVerificationLevel;
use AIArmada\Rewards\Enums\RewardAppealStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardMilestoneStatus;
use AIArmada\Rewards\Enums\RewardPayoutRequestStatus;
use AIArmada\Rewards\Enums\RewardRecoveryKind;
use AIArmada\Rewards\Features\Enrollment\Api\RewardEnrollmentConsentApi;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAppeal;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAppealDecision;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAwardEntry;
use AIArmada\Rewards\Features\Entitlements\Models\RewardCapCounter;
use AIArmada\Rewards\Features\Entitlements\Models\RewardMilestoneContribution;
use AIArmada\Rewards\Features\Entitlements\Models\RewardMilestoneCycle;
use AIArmada\Rewards\Features\Entitlements\Models\RewardRecovery;
use AIArmada\Rewards\Features\Entitlements\Models\RewardSourceComponentClaim;
use AIArmada\Rewards\Features\Entitlements\Persistence\RewardApprovalLocks;
use AIArmada\Rewards\Features\Entitlements\Persistence\RewardAwardGuard;
use AIArmada\Rewards\Features\Entitlements\Persistence\RewardLedgerWriter;
use AIArmada\Rewards\Features\Entitlements\Queries\RewardAwardReadinessMapper;
use AIArmada\Rewards\Features\Finance\Api\RewardBudgetApi;
use AIArmada\Rewards\Features\Finance\Api\RewardPayoutQueryApi;
use AIArmada\Rewards\Features\Points\Api\RewardPointsApi;
use AIArmada\Rewards\Features\Programs\Api\RewardPolicySnapshot;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Persistence\RewardUniqueViolation;
use AIArmada\Rewards\Queries\RewardModerationPolicyQuery;
use AIArmada\Rewards\Support\RewardCapWindows;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use AIArmada\Rewards\Support\RewardLedgerLockOrder;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Staff/system-driven award lifecycle transitions.
 *
 * Every transition appends an entry with actor/reason/evidence and stamps the
 * target's dedicated timestamp column once. Policy approval (held ->
 * approved) is recorded separately from actual component fulfillment:
 * recognition/points/badge fulfill through their dedicated actions in the
 * same transaction. Cash fulfillment stamps only when a CONFIRMED (paid)
 * payout request with a recorded operation and confirmation timestamp
 * exists — submitted-but-unpaid is
 * never presented as received. The payout pipeline (with provider calls
 * outside every transaction) runs before this transition, and no
 * monetary backing is ever fabricated here.
 * Benefit fulfillment delegates to the bound benefit catalog adapter and
 * refuses until one is bound.
 *
 * Guards: approval/fulfillment require a staff/admin user identity that is
 * not the recipient (caller own-approval is prohibited wherever identities
 * are supplied); rejection/reversal/correction additionally allow system
 * actors for job-driven corrections. Reversal of consumed point value opens
 * a dispute obligation instead of magically restoring value. Reversal with
 * active point reservations voids only host-attested unsubmitted holds and
 * blocks on any unknown reservation; the default null resolver attests
 * nothing, so unattested reversals refuse until the holds resolve through
 * ordinary release/capture.
 *
 * Qualifying authority: approval and fulfillment recheck current source
 * validity (unknown/cancelled/fraud-confirmed/corrected-withdrawn sources
 * refuse) through the reader boundary — the null reader truthfully refuses
 * every approval — plus the frozen source-qualification gates (outcomes,
 * categories, verification minimum, identity, attribution) evaluated by the
 * pure policy authority against the award's frozen rules at the original
 * decision time. Milestone aggregates recheck every frozen contributor's
 * current canonical evidence and cycle validity under lock; nothing is
 * skipped. Rejected awards carry no claim or cap consumption, so a
 * rejected-to-approved overturn must present explicit appeal override
 * evidence with targeted merit gates and acquire the same claim/cap
 * obligations as live evaluation; held/pending approvals verify the
 * obligations they already hold and never double-consume. Cash/benefit
 * approvals require financial readiness; unready candidates stay held and
 * are never falsely marked approved.
 */
final readonly class TransitionRewardAwardAction
{
    use AsAction;

    public function __construct(
        private ?RewardFinancialReadinessChecker $financialChecker = null,
        private ?RewardSourceFactReader $sourceReader = null,
        private ?RewardReservationResolver $reservationResolver = null,
    ) {}

    /**
     * @param  array<string, mixed>|null  $evidence
     */
    public function handle(
        RewardAward | string $award,
        RewardAwardStatus | string $to,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        ?array $evidence = null,
        ?string $sourceOperationId = null,
        ?CarbonInterface $decidedAt = null,
        ?CarbonInterface $pointsExpiresAt = null,
    ): RewardAward {
        RewardAwardGuard::findAwardOrFail($award);

        $toEnum = $to instanceof RewardAwardStatus ? $to : RewardAwardStatus::tryFrom($to);

        if (! $toEnum instanceof RewardAwardStatus) {
            throw new InvalidArgumentException('Unknown award status.');
        }

        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);
        RewardLedgerEntries::assertReason($reason);

        if ($sourceOperationId !== null && ($sourceOperationId === '' || mb_strlen($sourceOperationId) > 191)) {
            throw new InvalidArgumentException('Source operation id must be null or 1..191 characters.');
        }

        $decided = $decidedAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($decidedAt)->setTimezone('UTC');

        $expiresAt = $pointsExpiresAt === null ? null : CarbonImmutable::parse($pointsExpiresAt)->setTimezone('UTC');
        $awardId = $award instanceof RewardAward ? (string) $award->getKey() : $award;
        $checker = $this->financialChecker ?? app(RewardFinancialReadinessChecker::class);
        $reader = $this->sourceReader ?? app(RewardSourceFactReader::class);

        try {
            return DB::transaction(fn (): RewardAward => $this->attempt(
                $awardId,
                $toEnum,
                $actorType,
                $actorId,
                $actorRole,
                $reason,
                $evidence,
                $sourceOperationId,
                $decided,
                $expiresAt,
                $checker,
                $reader,
            ));
        } catch (QueryException $exception) {
            if (! RewardUniqueViolation::matches($exception)) {
                throw $exception;
            }

            $current = RewardAward::query()->whereKey($awardId)->first();

            if ($current instanceof RewardAward && $current->status === $toEnum) {
                return $current;
            }

            throw new InvalidArgumentException('Concurrent transition conflict; reload the award and retry.', 0, $exception);
        }
    }

    /**
     * @param  array<string, mixed>|null  $evidence
     */
    private function attempt(
        string $awardId,
        RewardAwardStatus $toEnum,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        ?array $evidence,
        ?string $sourceOperationId,
        CarbonImmutable $decided,
        ?CarbonImmutable $expiresAt,
        RewardFinancialReadinessChecker $checker,
        RewardSourceFactReader $reader,
    ): RewardAward {
        $pre = RewardAward::query()->whereKey($awardId)->first();

        if (! $pre instanceof RewardAward) {
            throw new InvalidArgumentException('Unknown reward award.');
        }

        $isMilestone = self::isMilestoneAward($pre);
        $needsQualifyingGates = in_array($toEnum, [RewardAwardStatus::Approved, RewardAwardStatus::Fulfilled], true);

        if ($toEnum === RewardAwardStatus::Approved) {
            RewardApprovalLocks::lockCoordinatorChain($pre);
        }

        if ($isMilestone && $needsQualifyingGates) {
            $this->lockMilestoneCycle($pre);
        }

        $locked = RewardApprovalLocks::lockAward($awardId);

        if (! $locked instanceof RewardAward) {
            throw new InvalidArgumentException('Unknown reward award.');
        }

        if ($locked->status === $toEnum) {
            return $locked;
        }

        if ($sourceOperationId !== null) {
            $prior = RewardAwardEntry::query()
                ->where('award_id', $locked->getKey())
                ->where('source_operation_id', $sourceOperationId)
                ->first();

            if ($prior instanceof RewardAwardEntry) {
                if ((string) $prior->to_status !== $toEnum->value) {
                    throw new InvalidArgumentException('Source operation id is already bound to a different transition; supply a fresh id.');
                }

                return $locked;
            }
        }

        if (! $locked->status->canTransitionTo($toEnum)) {
            throw new InvalidArgumentException(
                "Invalid award transition [{$locked->status->value}] -> [{$toEnum->value}]."
            );
        }

        if ($toEnum === RewardAwardStatus::Reversed
            && $locked->status === RewardAwardStatus::Fulfilled
            && $locked->component->requiresMoneyOrBenefitFulfillment()
            && ($evidence['reversal_prepared'] ?? null) !== true) {
            throw new InvalidArgumentException(
                'Fulfilled cash/benefit awards reverse only through the fulfillment connector; refusing blind reversal.'
            );
        }

        $this->assertRoleFor($locked, $toEnum, $actorType, $actorId, $actorRole);

        $entryEvidence = $evidence ?? [];
        $fromStatus = $locked->status;

        if ($locked->component === RewardComponent::Cash
            && in_array($toEnum, [RewardAwardStatus::Reversed, RewardAwardStatus::Corrected], true)) {
            $this->assertCashTerminalSafe($locked, $entryEvidence);
        }

        if ($locked->component->requiresMoneyOrBenefitFulfillment()
            && in_array($toEnum, [RewardAwardStatus::Approved, RewardAwardStatus::Fulfilled], true)) {
            $assessment = $toEnum === RewardAwardStatus::Fulfilled
                ? $checker->canFulfillFinancial(RewardAwardReadinessMapper::award($locked))
                : $checker->canApproveFinancial(RewardAwardReadinessMapper::award($locked));

            $entryEvidence['financial_readiness'] = [
                'ready' => $assessment->ready,
                'blockers' => $assessment->blockers,
                'notes' => $assessment->notes,
            ];

            if ($toEnum === RewardAwardStatus::Fulfilled && ! $assessment->ready) {
                throw new InvalidArgumentException(
                    'Refused: cash/benefit fulfillment requires completed financial readiness; the award stays approved. '
                    . 'Missing: ' . implode(', ', $assessment->blockers)
                );
            }

            if ($toEnum === RewardAwardStatus::Approved && ! $assessment->ready) {
                throw new InvalidArgumentException(
                    'Refused: cash/benefit approval requires funded financial readiness; the award stays a held candidate. '
                    . 'Missing: ' . implode(', ', $assessment->blockers)
                );
            }
        }

        $isOverturn = $fromStatus === RewardAwardStatus::Rejected && $toEnum === RewardAwardStatus::Approved;
        $meritOverride = [];

        if ($isOverturn) {
            $meritOverride = $this->assertOverturnAuthority($locked, $entryEvidence, $sourceOperationId, $actorType, $actorId, $actorRole);
            $this->obligateOverturnedCash($locked, $actorType, $actorId, $actorRole, $decided);
        } elseif (($entryEvidence['merit_override'] ?? null) !== null) {
            throw new InvalidArgumentException('Refused: merit overrides apply only to appeal overturns of rejected awards.');
        }

        if ($needsQualifyingGates) {
            $this->assertCurrentSourceValid($locked, $reader, $decided, $entryEvidence, $meritOverride, $isOverturn);
        }

        if ($isOverturn) {
            $this->acquireOverturnClaimAndCaps($locked, $decided);
        }

        if (! $isOverturn && $fromStatus !== RewardAwardStatus::Approved && $toEnum === RewardAwardStatus::Approved) {
            $this->verifyHeldObligations($locked, $decided);
        }

        if ($toEnum === RewardAwardStatus::Fulfilled) {
            $this->fulfillComponent($locked, $actorType, $actorId, $actorRole, $reason, $decided, $expiresAt);
        }

        if ($toEnum === RewardAwardStatus::Reversed && $locked->component === RewardComponent::Points) {
            $this->reverseConsumedPoints($locked, $actorType, $actorId, $actorRole, $reason, $decided);
        }

        if (in_array($toEnum, [RewardAwardStatus::Reversed, RewardAwardStatus::Corrected], true)
            && $locked->component === RewardComponent::Badge
        ) {
            $this->revokeFulfilledBadge($locked, $actorType, $actorId, $actorRole, $reason, $decided);
        }

        if (in_array($toEnum, [
            RewardAwardStatus::Rejected,
            RewardAwardStatus::Reversed,
            RewardAwardStatus::Corrected,
        ], true)) {
            $this->releaseRejectedCashObligation($locked, $actorType, $actorId, $actorRole, $decided);
        }

        $column = $toEnum->transitionColumn();

        if ($locked->getAttribute($column) !== null) {
            throw new InvalidArgumentException("Award [{$column}] is already stamped; transitions never rewrite history.");
        }

        $fromValue = $fromStatus->value;

        $locked->forceFill([
            'status' => $toEnum,
            $column => $decided,
        ])->save();

        RewardLedgerWriter::appendAwardEntry(
            $locked,
            $fromValue,
            $toEnum->value,
            $actorType,
            $actorId,
            $actorRole,
            $reason,
            $entryEvidence === [] ? null : $entryEvidence,
            $sourceOperationId,
            $decided,
        );

        if ($toEnum === RewardAwardStatus::Approved || $toEnum === RewardAwardStatus::Fulfilled) {
            try {
                app(RewardGratitudePlanner::class)->planFor(
                    (string) $locked->recipient_type,
                    (string) $locked->recipient_id,
                    ['awards'],
                    $decided,
                );
            } catch (InvalidArgumentException) {
            }
        } elseif ($toEnum === RewardAwardStatus::Reversed) {
            app(RewardGratitudePlanner::class)->cancelPendingFor(
                (string) $locked->recipient_type,
                (string) $locked->recipient_id,
                'award-reversed',
                $decided,
            );
        }

        return $locked->refresh();
    }

    private function lockMilestoneCycle(RewardAward $pre): void
    {
        $source = $pre->getAttribute('source_snapshot');
        $cycleId = is_array($source) ? ($source['cycle_id'] ?? null) : null;

        if (! is_string($cycleId) || $cycleId === '') {
            throw new InvalidArgumentException('Milestone award carries no frozen cycle; refusing an unqualified fulfillment.');
        }

        $cycle = RewardMilestoneCycle::query()->whereKey($cycleId)->lockForUpdate()->first();

        if (! $cycle instanceof RewardMilestoneCycle) {
            throw new InvalidArgumentException('Milestone cycle is missing; refusing an unqualified fulfillment.');
        }

        RewardMilestoneContribution::query()
            ->where('cycle_id', $cycle->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  array<string, mixed>  $entryEvidence
     * @param  list<string>  $meritOverride
     */
    private function assertCurrentSourceValid(
        RewardAward $award,
        RewardSourceFactReader $reader,
        CarbonImmutable $decided,
        array &$entryEvidence,
        array $meritOverride,
        bool $isOverturn,
    ): void {
        if (self::isMilestoneAward($award)) {
            $this->assertMilestoneContributorsValid($award, $reader, $decided, $entryEvidence);

            return;
        }

        $fact = $reader->read((string) $award->source_business_key);

        if (! $fact instanceof RewardSourceFact) {
            throw new InvalidArgumentException('Refused: unknown_source has no readable current fact; approval requires current source validity.');
        }

        $entryEvidence['source_recheck'] = [
            'fraud_status' => $fact->fraudStatus->value,
            'correction_status' => $fact->correctionStatus->value,
            'is_valid' => $fact->isValid,
            'verification' => $fact->verification->value,
            'checked_at' => $decided->toIso8601String(),
        ];

        if (! $fact->isValid) {
            throw new InvalidArgumentException('Refused: source_invalid at approval time; the award cannot advance.');
        }

        if ($fact->isBot) {
            throw new InvalidArgumentException('Refused: source_bot_excluded at approval time.');
        }

        if ($fact->isCancelled) {
            throw new InvalidArgumentException('Refused: source_cancelled at approval time.');
        }

        if ($fact->correctionStatus->value === 'withdrawn') {
            throw new InvalidArgumentException('Refused: source_withdrawn at approval time.');
        }

        if ($fact->fraudStatus->value === 'confirmed') {
            throw new InvalidArgumentException('Refused: fraud_confirmed at approval time.');
        }

        if ($fact->fraudStatus->value === 'suspect' && ! in_array('fraud_suspect_held', $meritOverride, true)) {
            throw new InvalidArgumentException('Refused: fraud_suspect_held at approval time; the award stays held.');
        }

        if ($fact->fraudStatus->value === 'suspect') {
            $entryEvidence['source_recheck']['fraud_suspect'] = 'cleared-by-merit-override';
        }

        if (! self::beneficiaryBinds($fact, $award->beneficiary_role, (string) $award->recipient_id)) {
            throw new InvalidArgumentException('Refused: beneficiary_mismatch at approval time.');
        }

        $this->assertFrozenSourceQualification($award, $fact, $decided, $entryEvidence, $meritOverride, $isOverturn);
    }

    /**
     * Milestone aggregate recheck: the frozen contributor set is re-read
     * against current canonical evidence while the cycle, contribution, and
     * award locks are held. A contributor that became cancelled, withdrawn,
     * fraud-confirmed, unverified, role-unbound, or otherwise unqualified
     * after achievement — but before the invalidation hook runs — refuses
     * fulfillment; revoked contributions are excluded, so above-target
     * cycles fulfill once the hook has processed the correction. Each
     * contribution is checked under its own stored contributor_role:
     * attribution is demanded only for sharer-bound roles, and the fact
     * must still bind that role to the award recipient.
     *
     * @param  array<string, mixed>  $entryEvidence
     */
    private function assertMilestoneContributorsValid(
        RewardAward $award,
        RewardSourceFactReader $reader,
        CarbonImmutable $decided,
        array &$entryEvidence,
    ): void {
        $source = $award->getAttribute('source_snapshot');
        $cycleId = is_array($source) ? ($source['cycle_id'] ?? null) : null;

        if (! is_string($cycleId) || $cycleId === '') {
            throw new InvalidArgumentException('Refused: milestone award carries no frozen cycle; fulfillment requires qualified evidence.');
        }

        $cycle = RewardMilestoneCycle::query()->whereKey($cycleId)->lockForUpdate()->first();

        if (! $cycle instanceof RewardMilestoneCycle
            || (string) $cycle->award_id !== (string) $award->getKey()
        ) {
            throw new InvalidArgumentException('Refused: milestone cycle binding is incoherent; fulfillment requires an achieved cycle.');
        }

        if ($cycle->status !== RewardMilestoneStatus::Achieved || $cycle->invalidated_at !== null) {
            throw new InvalidArgumentException('Refused: milestone cycle is no longer achieved; fulfillment requires an achieved cycle.');
        }

        if ((int) $cycle->current_count < (int) $cycle->target_count) {
            throw new InvalidArgumentException('Refused: milestone cycle is below its target; fulfillment requires an achieved cycle.');
        }

        $contributions = RewardMilestoneContribution::query()
            ->where('cycle_id', $cycle->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->filter(static fn (RewardMilestoneContribution $c): bool => $c->revoked_at === null)
            ->values();

        if ($contributions->count() < (int) $cycle->target_count) {
            throw new InvalidArgumentException('Refused: milestone cycle is below its target; fulfillment requires an achieved cycle.');
        }

        $version = $award->policy_version_id !== null
            ? app(RewardProgramLockApi::class)->findPolicy((string) $award->program_id, (string) $award->policy_version_id)
            : null;

        if ($version === null) {
            throw new InvalidArgumentException('Refused: milestone award carries no frozen policy version; fulfillment requires qualified evidence.');
        }

        $milestone = $this->frozenMilestoneDefinition($version, $award);
        $eligibility = is_array($version->rules['eligibility'] ?? null) ? $version->rules['eligibility'] : [];
        $minimumSource = $milestone['min_verification'] ?? ($eligibility['min_verification'] ?? null);
        $minimum = is_string($minimumSource)
            ? RewardVerificationLevel::tryFrom($minimumSource)
            : null;
        $firstOnly = ($milestone['first_only'] ?? false) === true;

        $checked = [];

        foreach ($contributions as $contribution) {
            $key = (string) $contribution->source_business_key;
            $fact = $reader->read($key);

            if (! $fact instanceof RewardSourceFact) {
                throw new InvalidArgumentException("Refused: contributor [{$key}] is unknown_source; the milestone cannot fulfill until its evidence is readable.");
            }

            if (! $fact->isValid) {
                throw new InvalidArgumentException("Refused: contributor [{$key}] is source_invalid; the milestone cannot fulfill until its correction is processed.");
            }

            if ($fact->isBot) {
                throw new InvalidArgumentException("Refused: contributor [{$key}] is source_bot_excluded; the milestone cannot fulfill until its correction is processed.");
            }

            if ($fact->isCancelled) {
                throw new InvalidArgumentException("Refused: contributor [{$key}] is source_cancelled; the milestone cannot fulfill until its correction is processed.");
            }

            if ($fact->correctionStatus->value === 'withdrawn') {
                throw new InvalidArgumentException("Refused: contributor [{$key}] is source_withdrawn; the milestone cannot fulfill until its correction is processed.");
            }

            if ($fact->fraudStatus->value === 'confirmed') {
                throw new InvalidArgumentException("Refused: contributor [{$key}] is fraud_confirmed; the milestone cannot fulfill until its correction is processed.");
            }

            if ($fact->fraudStatus->value === 'suspect') {
                throw new InvalidArgumentException("Refused: contributor [{$key}] is fraud_suspect_held; the milestone stays approved until the review clears.");
            }

            if (! $fact->isClaimedIdentity) {
                throw new InvalidArgumentException("Refused: contributor [{$key}] is guest_unclaimed; the milestone cannot fulfill until its correction is processed.");
            }

            $contributorRole = RewardBeneficiaryRole::tryFrom((string) $contribution->contributor_role);

            if (! $contributorRole instanceof RewardBeneficiaryRole) {
                throw new InvalidArgumentException("Refused: contributor [{$key}] carries an unknown role; the milestone cannot fulfill until its correction is processed.");
            }

            if (! $fact->isAttributed && $contributorRole->requiresAttribution()) {
                throw new InvalidArgumentException("Refused: contributor [{$key}] is unattributed; the milestone cannot fulfill until its correction is processed.");
            }

            if ($fact->actorId !== null && $fact->sharerId !== null && $fact->actorId === $fact->sharerId) {
                throw new InvalidArgumentException("Refused: contributor [{$key}] is self_credit_excluded; the milestone cannot fulfill until its correction is processed.");
            }

            if (! $contributorRole->binds($fact->actorId, $fact->actorRole, $fact->sharerId, (string) $award->recipient_id)) {
                throw new InvalidArgumentException("Refused: contributor [{$key}] no longer binds the contributor role to the recipient; the milestone cannot fulfill until its correction is processed.");
            }

            if ($fact->outcome !== (string) $contribution->outcome) {
                throw new InvalidArgumentException("Refused: contributor [{$key}] outcome changed; the milestone cannot fulfill until its correction is processed.");
            }

            if ($firstOnly && ! $fact->isFirstTime) {
                throw new InvalidArgumentException("Refused: contributor [{$key}] is recurring and the frozen milestone accepts first-time facts only; the milestone cannot fulfill until its correction is processed.");
            }

            if ($minimum instanceof RewardVerificationLevel
                && ! $fact->verification->satisfiesFor($minimum, $fact->outcome, RewardModerationPolicyQuery::outcomes())
            ) {
                throw new InvalidArgumentException("Refused: contributor [{$key}] is verification_insufficient under the frozen policy; the milestone cannot fulfill until its correction is processed.");
            }

            $checked[] = [
                'source' => $key,
                'contributor_role' => $contributorRole->value,
                'verification' => $fact->verification->value,
                'fraud_status' => $fact->fraudStatus->value,
                'correction_status' => $fact->correctionStatus->value,
            ];
        }

        $entryEvidence['source_recheck'] = [
            'aggregate' => 'milestone',
            'cycle_id' => $cycleId,
            'target_count' => (int) $cycle->target_count,
            'contributor_count' => $contributions->count(),
            'contributors' => $checked,
            'checked_at' => $decided->toIso8601String(),
        ];
    }

    /**
     * Frozen source-qualification recheck for ordinary awards: the CURRENT
     * fact is evaluated by the existing pure policy authority against the
     * award's FROZEN rules (outcomes, categories, verification minimum,
     * first-only, identity, attribution) at the ORIGINAL decision time, so a
     * still-underverified or otherwise disqualified held source cannot
     * advance. Program/enrollment/acceptance values come from the frozen
     * evaluation-time snapshots — pause/leave never discard earned
     * obligations, and the award keeps its original recipient/consent/earning
     * terms. Policy Hold verdicts pass: staff review is exactly what resolves
     * a hold.
     *
     * @param  array<string, mixed>  $entryEvidence
     * @param  list<string>  $meritOverride
     */
    private function assertFrozenSourceQualification(
        RewardAward $award,
        RewardSourceFact $fact,
        CarbonImmutable $decided,
        array &$entryEvidence,
        array $meritOverride,
        bool $isOverturn,
    ): void {
        $policy = $award->getAttribute('policy_snapshot');

        if (! is_array($policy) || ! is_array($policy['eligibility'] ?? null)) {
            throw new InvalidArgumentException('Refused: frozen policy snapshot is missing mandatory qualification terms.');
        }

        $materialHash = $policy['material_terms_hash'] ?? null;

        if (! is_string($materialHash) || $materialHash === '') {
            throw new InvalidArgumentException('Refused: frozen policy snapshot is missing mandatory qualification terms.');
        }

        $decision = $this->originalDecisionTime($award, $decided);
        $consent = $award->getAttribute('consent_snapshot');

        if (is_array($consent) && is_string($consent['acceptance_id'] ?? null) && $consent['acceptance_id'] !== '') {
            $acceptanceId = $consent['acceptance_id'];
            $acceptanceHash = $consent['material_terms_hash'] ?? null;
            $acceptedAt = $consent['accepted_at'] ?? null;

            if (! is_string($acceptanceHash) || ! is_string($acceptedAt)) {
                throw new InvalidArgumentException('Refused: frozen consent snapshot is incoherent.');
            }

            $enrollmentId = $award->enrollment_id !== null ? (string) $award->enrollment_id : null;

            if ($enrollmentId === null) {
                throw new InvalidArgumentException('Refused: frozen consent snapshot is incoherent.');
            }

            $joinedAt = $this->coveringJoinedAt($enrollmentId, $decision);

            if ($joinedAt === null) {
                throw new InvalidArgumentException('Refused: frozen enrollment coverage is incoherent; the award cannot advance.');
            }

            $acceptance = [
                'id' => $acceptanceId,
                'hash' => $acceptanceHash,
                'accepted_at' => CarbonImmutable::parse($acceptedAt)->setTimezone('UTC'),
                'joined_at' => $joinedAt,
                'via_override' => false,
            ];
        } else {
            if (! $isOverturn || ! in_array('enrollment_prerequisites', $meritOverride, true)) {
                throw new InvalidArgumentException('Refused: unresolved consent cannot advance without an explicit enrollment-prerequisites merit override.');
            }

            $acceptance = $this->resolveOverturnMembership($award, $decision);

            if ($acceptance === null) {
                throw new InvalidArgumentException('Refused: overturn requires an enrolled member with covering terms acceptance at the earning decision.');
            }
        }

        $components = [];

        foreach ((is_array($policy['components'] ?? null) ? $policy['components'] : []) as $entry) {
            if (is_array($entry) && is_string($entry['type'] ?? null)) {
                $components[] = $entry['type'];
            }
        }

        $stacking = is_array($policy['stacking'] ?? null) ? $policy['stacking'] : [];

        $context = new RewardPreviewContext(
            programFamilyKey: $award->family_key,
            programStatus: RewardProgramStatus::Active,
            versionFound: true,
            versionId: $award->policy_version_id !== null ? (string) $award->policy_version_id : null,
            versionNumber: isset($policy['policy_version']) && is_int($policy['policy_version']) ? $policy['policy_version'] : null,
            versionRules: [
                'eligibility' => $policy['eligibility'],
                'windows' => is_array($policy['windows'] ?? null) ? $policy['windows'] : [],
                'holds' => is_array($policy['holds'] ?? null) ? $policy['holds'] : [],
                'components' => is_array($policy['components'] ?? null) ? $policy['components'] : [],
            ],
            versionComponents: $components,
            versionMaterialHash: $materialHash,
            versionEffectiveFrom: isset($policy['effective_from']) && is_string($policy['effective_from'])
                ? CarbonImmutable::parse($policy['effective_from'])->setTimezone('UTC')
                : null,
            compatibleWith: array_values(array_filter(
                is_array($stacking['compatible_with'] ?? null) ? $stacking['compatible_with'] : [],
                is_string(...)
            )),
            enrollmentExists: true,
            enrollmentActiveAtDecision: true,
            acceptanceId: $acceptance['id'],
            acceptanceMaterialHash: $acceptance['hash'],
            acceptanceAcceptedAt: $acceptance['accepted_at'],
            hasPriorAcceptance: true,
            relevantPeriodJoinedAt: $acceptance['joined_at'],
            fixture: new RewardPreviewFixture(
                sourceBusinessKey: $fact->sourceBusinessKey,
                outcome: $fact->outcome,
                category: $fact->category,
                occurredAt: $fact->occurredAt,
                verification: $fact->verification,
                isFirstTime: $fact->isFirstTime,
                actorId: $fact->actorId,
                sharerId: $fact->sharerId,
                isClaimedIdentity: $fact->isClaimedIdentity,
                isAttributed: $fact->isAttributed,
                isAmbiguousDevice: $fact->isAmbiguousDevice,
                claimedFamilyKeys: [],
                isBot: $fact->isBot,
                isCancelled: $fact->isCancelled,
                isValidSource: $fact->isValid,
                beneficiaryRole: $award->beneficiary_role,
            ),
            requestedComponent: $award->component,
            decisionTime: $decision,
            moderatedOutcomes: RewardModerationPolicyQuery::outcomes(),
        );

        $verdict = (app(RewardPreviewEvaluator::class))->evaluate($context);
        $reasons = array_map(static fn (RewardPreviewReason $reason): string => $reason->value, $verdict->reasons);

        if ($verdict->decision === RewardPreviewDecision::Ineligible) {
            $primary = self::primaryEngineReason($verdict->reasons);

            throw new InvalidArgumentException("Refused: {$primary} at approval time; the award cannot advance under its frozen policy.");
        }

        $entryEvidence['frozen_qualification'] = [
            'verdict' => $verdict->decision === RewardPreviewDecision::Hold ? 'hold-resolved-by-review' : 'eligible',
            'reasons' => $reasons,
            'membership_via_override' => $acceptance['via_override'],
            'checked_at' => $decided->toIso8601String(),
        ];
    }

    /**
     * @param  list<RewardPreviewReason>  $reasons
     */
    private static function primaryEngineReason(array $reasons): string
    {
        foreach ($reasons as $reason) {
            if ($reason !== RewardPreviewReason::Ok && $reason !== RewardPreviewReason::LiveChecksDeferred) {
                return $reason->value;
            }
        }

        return RewardPreviewReason::Ok->value;
    }

    private function originalDecisionTime(RewardAward $award, CarbonImmutable $decided): CarbonImmutable
    {
        foreach (['held_at', 'approved_at', 'rejected_at'] as $column) {
            $value = $award->getAttribute($column);

            if ($value !== null) {
                return CarbonImmutable::parse($value)->setTimezone('UTC');
            }
        }

        return $decided;
    }

    private function coveringJoinedAt(string $enrollmentId, CarbonImmutable $decision): ?CarbonImmutable
    {
        return app(RewardEnrollmentConsentApi::class)->coveringJoinedAt($enrollmentId, $decision);
    }

    /**
     * Overturn membership for rejected awards with unresolved frozen consent:
     * real enrollment history covering the earning decision plus a
     * matching-hash acceptance — never synthesized values. The caller must
     * already hold the explicit enrollment-prerequisites merit override.
     *
     * @return array{id: string, hash: string, accepted_at: CarbonImmutable, joined_at: ?CarbonImmutable, via_override: true}|null
     */
    private function resolveOverturnMembership(RewardAward $award, CarbonImmutable $decision): ?array
    {
        if ($award->getAttribute('program_id') === null) {
            return null;
        }

        $policy = $award->getAttribute('policy_snapshot');
        $materialHash = is_array($policy) ? ($policy['material_terms_hash'] ?? null) : null;

        if (! is_string($materialHash) || $materialHash === '') {
            return null;
        }

        $consent = app(RewardEnrollmentConsentApi::class)->findConsent(
            (string) $award->program_id,
            (string) $award->recipient_type,
            (string) $award->recipient_id,
            $materialHash,
            $decision,
        );

        if ($consent === null) {
            return null;
        }

        return [
            'id' => $consent->acceptanceId,
            'hash' => $consent->materialHash,
            'accepted_at' => $consent->acceptedAt,
            'joined_at' => $consent->joinedAt,
            'via_override' => true,
        ];
    }

    /**
     * Held/pending approvals confirm the obligations evaluation already
     * recorded — the family's source claim plus every frozen cap counter —
     * without consuming anything twice. Claims and counters are never
     * deleted, so absence means incoherence, never a retry.
     */
    private function verifyHeldObligations(RewardAward $award, CarbonImmutable $decided): void
    {
        $claim = RewardSourceComponentClaim::query()
            ->where('source_business_key', (string) $award->source_business_key)
            ->where('component', $award->component->value)
            ->where('beneficiary_role', $award->beneficiary_role->value)
            ->where('family_key', $award->family_key)
            ->first();

        if (! $claim instanceof RewardSourceComponentClaim) {
            throw new InvalidArgumentException('Refused: held award carries no source claim; the approval is incoherent.');
        }

        if ($award->policy_version_id === null) {
            throw new InvalidArgumentException('Refused: held award carries no frozen policy version; the approval is incoherent.');
        }

        $version = app(RewardProgramLockApi::class)->findPolicy((string) $award->program_id, (string) $award->policy_version_id);

        if ($version === null) {
            throw new InvalidArgumentException('Refused: held award carries no frozen policy version; the approval is incoherent.');
        }

        $caps = $version->rules['caps'] ?? null;

        if (! is_array($caps) || $caps === []) {
            return;
        }

        $decision = $this->originalDecisionTime($award, $decided);
        $recipientKey = RewardCapWindows::recipientKey((string) $award->recipient_type, (string) $award->recipient_id);
        $targets = [];

        foreach ($caps as $cap) {
            if (! is_array($cap) || ! is_string($cap['scope'] ?? null) || ! is_int($cap['limit'] ?? null)) {
                continue;
            }

            $keys = RewardCapWindows::keysFor(
                $cap['scope'],
                $award->family_key,
                (string) $award->program_id,
                $recipientKey,
                (string) $award->source_business_key,
                $award->component->value,
                $decision,
            );

            $targets[$keys['cap_key'] . '|' . $keys['window_key']] = [
                'scope' => $cap['scope'],
                'limit' => $cap['limit'],
                'cap_key' => $keys['cap_key'],
                'window_key' => $keys['window_key'],
            ];
        }

        foreach (RewardLedgerLockOrder::sorted(array_keys($targets)) as $ordered) {
            $target = $targets[$ordered];

            $counter = RewardCapCounter::query()
                ->where('cap_key', $target['cap_key'])
                ->where('window_key', $target['window_key'])
                ->lockForUpdate()
                ->first();

            if (! $counter instanceof RewardCapCounter) {
                throw new InvalidArgumentException('Refused: held award carries no cap obligation for scope [' . $target['scope'] . ']; the approval is incoherent.');
            }

            if ($counter->limit_value !== $target['limit']) {
                throw new InvalidArgumentException("Cap [{$target['scope']}] limit changed under a frozen window; refusing an incoherent approval.");
            }
        }
    }

    private static function beneficiaryBinds(RewardSourceFact $fact, RewardBeneficiaryRole $role, string $recipientId): bool
    {
        return $role->binds($fact->actorId, $fact->actorRole, $fact->sharerId, $recipientId);
    }

    /**
     * Terminal rejection/reversal/correction retires the held cash
     * obligation: the award is no longer a debt, so its reserve returns
     * under the same authority (same key the request path retires), and
     * idempotent replay makes a second release — or a release after a
     * payout request already retired it — a silent no-op instead of a
     * double credit.
     */
    private function releaseRejectedCashObligation(
        RewardAward $award,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        CarbonImmutable $decided,
    ): void {
        if ($award->component !== RewardComponent::Cash) {
            return;
        }

        $epoch = $award->getAttribute('obligation_epoch');
        $minor = $award->getAttribute('obligated_minor');

        if (! is_int($epoch) || ! is_int($minor) || $minor <= 0) {
            return;
        }

        $amount = $award->amount_snapshot ?? [];
        $currency = (string) ($amount['currency'] ?? '');

        if ($currency === '') {
            return;
        }

        $programId = (string) $award->program_id;

        app(RewardBudgetApi::class)->releaseObligation(
            $programId,
            $currency,
            (string) $award->getKey(),
            $minor,
            $epoch,
            $actorType,
            $actorId,
            $actorRole,
            $decided,
        );
    }

    /**
     * A rejected-to-approved overturn resurrects the debt under a fresh
     * obligation epoch: the rejection retired epoch N, so the revived
     * award reserves under epoch N+1 and can never replay under the
     * retired key. Runs after authority checks and before the status
     * stamp (same transaction), so a refused overturn leaves no debt.
     */
    private function obligateOverturnedCash(
        RewardAward $award,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        CarbonImmutable $decided,
    ): void {
        if ($award->component !== RewardComponent::Cash) {
            return;
        }

        $amount = $award->amount_snapshot ?? [];
        $minor = $amount['minor_units'] ?? null;
        $currency = (string) ($amount['currency'] ?? '');

        if (! is_int($minor) || $minor <= 0 || $currency === '') {
            throw new InvalidArgumentException('Cash awards must freeze a positive minor-unit amount and currency.');
        }

        $programId = (string) $award->program_id;
        $previousEpoch = $award->getAttribute('obligation_epoch');
        $epoch = (is_int($previousEpoch) ? $previousEpoch : 0) + 1;

        app(RewardBudgetApi::class)->reserveObligation(
            $programId,
            $currency,
            (string) $award->getKey(),
            $minor,
            $epoch,
            $actorType,
            $actorId,
            $actorRole,
            $decided,
        );

        $award->forceFill(['obligation_epoch' => $epoch, 'obligated_minor' => $minor])->save();
    }

    public static function isMilestoneAward(RewardAward $award): bool
    {
        $policy = $award->getAttribute('policy_snapshot');

        return is_array($policy)
            && is_string($policy['milestone_key'] ?? null)
            && $policy['milestone_key'] !== '';
    }

    /**
     * @return array<string, mixed>
     */
    private function frozenMilestoneDefinition(RewardPolicySnapshot $version, RewardAward $award): array
    {
        $policy = $award->getAttribute('policy_snapshot');
        $milestoneKey = is_array($policy) ? ($policy['milestone_key'] ?? null) : null;

        if (! is_string($milestoneKey) || $milestoneKey === '') {
            throw new InvalidArgumentException('Refused: milestone award carries no frozen milestone definition; fulfillment requires qualified evidence.');
        }

        foreach (is_array($version->rules['milestones'] ?? null) ? $version->rules['milestones'] : [] as $milestone) {
            if (is_array($milestone) && ($milestone['key'] ?? null) === $milestoneKey) {
                return $milestone;
            }
        }

        throw new InvalidArgumentException('Refused: milestone award carries no frozen milestone definition; fulfillment requires qualified evidence.');
    }

    /**
     * Targeted merit-override gates an appeal review may explicitly clear.
     * Fraud suspicion is reviewable evidence; enrollment prerequisites cover
     * rejected awards that froze no consent because evaluation rejected them
     * before the membership checks. Every other gate — validity, bot,
     * cancellation, withdrawal, confirmed fraud, verification, outcome,
     * beneficiary, caps, claims, finance — is never overridable.
     *
     * @var list<string>
     */
    public const array MERIT_OVERRIDE_GATES = ['fraud_suspect_held', 'enrollment_prerequisites'];

    /**
     * @param  array<string, mixed>  $entryEvidence
     * @return list<string>
     */
    private function assertOverturnAuthority(
        RewardAward $award,
        array $entryEvidence,
        ?string $sourceOperationId,
        string $actorType,
        ?string $actorId,
        string $actorRole,
    ): array {
        $appealId = $entryEvidence['appeal_id'] ?? null;
        $authority = $entryEvidence['override_authority'] ?? null;

        if (! is_string($appealId) || ! Str::isUuid($appealId)
            || $authority !== 'appeal-merit-override'
            || $sourceOperationId !== 'appeal-overturn:' . $appealId
        ) {
            throw new InvalidArgumentException('Refused: rejected-to-approved overturns require explicit appeal-merit-override evidence and an appeal-overturn operation id.');
        }

        $appeal = RewardAppeal::query()
            ->whereKey($appealId)
            ->where('award_id', $award->getKey())
            ->lockForUpdate()
            ->first();

        if (! $appeal instanceof RewardAppeal || $appeal->status !== RewardAppealStatus::Overturned) {
            throw new InvalidArgumentException('Refused: overturn requires an overturned appeal belonging to this award.');
        }

        $decision = $appeal->decisions()->reorder('seq', 'desc')->first();

        if (! $decision instanceof RewardAppealDecision
            || $decision->to_status !== RewardAppealStatus::Overturned->value
            || $decision->actor_type !== $actorType
            || $decision->actor_id !== $actorId
            || $decision->actor_role !== $actorRole
        ) {
            throw new InvalidArgumentException('Refused: overturn authority must match the recorded appeal reviewer.');
        }

        $override = $entryEvidence['merit_override'] ?? [];

        if ($override !== ($decision->evidence['merit_override'] ?? [])) {
            throw new InvalidArgumentException('Refused: merit overrides must match the recorded appeal decision.');
        }

        if (! is_array($override) || ! array_is_list($override)) {
            throw new InvalidArgumentException('Refused: merit overrides must be an explicit list of gate names.');
        }

        foreach ($override as $gate) {
            if (! is_string($gate) || ! in_array($gate, self::MERIT_OVERRIDE_GATES, true)) {
                throw new InvalidArgumentException('Refused: unknown merit-override gate [' . (is_string($gate) ? $gate : gettype($gate)) . ']; overrides are explicit and targeted.');
            }
        }

        return array_values(array_unique($override));
    }

    private function acquireOverturnClaimAndCaps(RewardAward $award, CarbonImmutable $decided): void
    {
        $version = $award->policy_version_id !== null
            ? app(RewardProgramLockApi::class)->findPolicy((string) $award->program_id, (string) $award->policy_version_id)
            : null;

        if ($version === null) {
            throw new InvalidArgumentException('Refused: overturn requires the frozen policy version; milestone aggregates overturn through contribution correction.');
        }

        $compatible = array_values(array_filter($version->compatibleWith, is_string(...)));

        $claims = RewardSourceComponentClaim::query()
            ->where('source_business_key', (string) $award->source_business_key)
            ->where('component', $award->component->value)
            ->where('beneficiary_role', $award->beneficiary_role->value)
            ->orderBy('family_key')
            ->lockForUpdate()
            ->get();

        foreach ($claims as $claim) {
            if ($claim->family_key === $award->family_key) {
                throw new InvalidArgumentException('Refused: stacking_conflict — this family already holds the source claim.');
            }

            if (! in_array($claim->family_key, $compatible, true)
                || ! in_array($award->family_key, $claim->compatible_snapshot, true)
            ) {
                throw new InvalidArgumentException('Refused: stacking_conflict — an incompatible family already holds the source claim.');
            }
        }

        $rules = $version->rules;
        $caps = is_array($rules['caps'] ?? null) ? $rules['caps'] : [];
        $recipientKey = RewardCapWindows::recipientKey((string) $award->recipient_type, (string) $award->recipient_id);
        $targets = [];

        foreach ($caps as $cap) {
            if (! is_array($cap) || ! is_string($cap['scope'] ?? null) || ! is_int($cap['limit'] ?? null)) {
                continue;
            }

            $keys = RewardCapWindows::keysFor(
                $cap['scope'],
                $award->family_key,
                (string) $award->program_id,
                $recipientKey,
                (string) $award->source_business_key,
                $award->component->value,
                $decided,
            );

            $targets[$keys['cap_key'] . '|' . $keys['window_key']] = [
                'scope' => $cap['scope'],
                'limit' => $cap['limit'],
                'cap_key' => $keys['cap_key'],
                'window_key' => $keys['window_key'],
            ];
        }

        foreach (RewardLedgerLockOrder::sorted(array_keys($targets)) as $ordered) {
            $target = $targets[$ordered];

            $counter = RewardCapCounter::query()
                ->where('cap_key', $target['cap_key'])
                ->where('window_key', $target['window_key'])
                ->lockForUpdate()
                ->first();

            if (! $counter instanceof RewardCapCounter) {
                $counter = RewardCapCounter::query()->create([
                    'cap_key' => $target['cap_key'],
                    'window_key' => $target['window_key'],
                    'family_key' => $target['scope'] === 'family_source_component' ? '*' : $award->family_key,
                    'scope' => $target['scope'],
                    'limit_value' => $target['limit'],
                    'consumed' => 0,
                ]);
            }

            if ($counter->limit_value !== $target['limit']) {
                throw new InvalidArgumentException("Cap [{$target['scope']}] limit changed under a frozen window; refusing to overspend.");
            }

            if ($counter->consumed >= $counter->limit_value) {
                throw new InvalidArgumentException('Refused: cap_exceeded for scope [' . $target['scope'] . ']; overturn cannot bypass quotas.');
            }

            $counter->forceFill(['consumed' => $counter->consumed + 1])->save();
        }

        RewardSourceComponentClaim::query()->create([
            'source_business_key' => (string) $award->source_business_key,
            'component' => $award->component,
            'beneficiary_role' => $award->beneficiary_role,
            'family_key' => $award->family_key,
            'program_id' => $award->program_id,
            'award_id' => $award->getKey(),
            'compatible_snapshot' => $compatible,
            'claimed_at' => $decided,
        ]);
    }

    private function assertRoleFor(
        RewardAward $award,
        RewardAwardStatus $to,
        string $actorType,
        ?string $actorId,
        string $actorRole,
    ): void {
        $staffDecision = in_array($to, [
            RewardAwardStatus::Approved,
            RewardAwardStatus::Fulfilled,
        ], true);

        if ($staffDecision && ($actorType !== 'user' || ! in_array($actorRole, ['staff', 'admin'], true))) {
            throw new InvalidArgumentException('Approval and fulfillment require a staff/admin user identity.');
        }

        if (! $staffDecision && ! in_array($actorRole, ['staff', 'admin', 'system'], true)) {
            throw new InvalidArgumentException('Award transitions require a staff/admin/system identity.');
        }

        if ($actorType === 'user'
            && $actorId !== null
            && $actorId === (string) $award->recipient_id
            && in_array($to, [RewardAwardStatus::Approved, RewardAwardStatus::Fulfilled], true)
        ) {
            throw new InvalidArgumentException('Caller own-approval is prohibited: the approver must not be the recipient.');
        }
    }

    private function fulfillComponent(
        RewardAward $award,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        CarbonImmutable $decided,
        ?CarbonImmutable $pointsExpiresAt,
    ): void {
        $amount = $award->amount_snapshot;

        if ($award->component === RewardComponent::Points) {
            $points = $amount['points'] ?? null;
            $unit = $amount['unit'] ?? null;

            if (! is_int($points) || ! is_string($unit)) {
                throw new InvalidArgumentException('Points award amount snapshot is missing points/unit.');
            }

            $frozenExpiry = self::frozenPointsExpiry($amount, $decided);

            if ($pointsExpiresAt !== null) {
                $caller = $pointsExpiresAt->setTimezone('UTC')->toIso8601String();
                $frozen = $frozenExpiry?->setTimezone('UTC')->toIso8601String();

                if ($caller !== $frozen) {
                    throw new InvalidArgumentException('Points expiry derives from frozen published terms; caller expiry must match or be omitted.');
                }
            }

            app(RewardPointsApi::class)->credit(
                (string) $award->recipient_type,
                (string) $award->recipient_id,
                $award->family_key,
                $unit,
                $points,
                $decided,
                $frozenExpiry,
                (string) $award->getKey(),
                $award->getAttribute('program_id') !== null ? (string) $award->program_id : null,
                null,
                $actorType,
                $actorId,
                'award-fulfillment:' . $reason,
                $decided,
            );
        }

        if ($award->component === RewardComponent::Cash) {
            $this->fulfillCash($award, $decided);
        }

        if ($award->component === RewardComponent::Benefit) {
            $this->fulfillBenefit($award, $decided);
        }

        if ($award->component === RewardComponent::Badge) {
            $badgeKey = $amount['badge_key'] ?? null;

            if (! is_string($badgeKey)) {
                throw new InvalidArgumentException('Badge award amount snapshot is missing badge_key.');
            }

            GrantRewardBadgeAction::run(
                (string) $award->recipient_type,
                (string) $award->recipient_id,
                $award->family_key,
                $badgeKey,
                $award->getAttribute('program_id') !== null ? (string) $award->program_id : null,
                (string) $award->getKey(),
                $actorType,
                $actorId,
                $actorRole,
                $reason,
                null,
                $decided,
            );
        }
    }

    /**
     * Cash reversal/correction is safe only when Finance proves no provider
     * operation can still move money. An open, ambiguous, or in-flight payout
     * refuses until the operator settles it. A confirmed payout additionally
     * requires the recovery-aware connector to have prepared recovery first.
     *
     * @param  array<string, mixed>  $entryEvidence
     */
    private function assertCashTerminalSafe(RewardAward $award, array $entryEvidence): void
    {
        $request = app(RewardPayoutQueryApi::class)->forAward((string) $award->getKey(), lock: true);

        if ($request === null) {
            return;
        }

        if (in_array($request->status, [
            RewardPayoutRequestStatus::Failed->value,
            RewardPayoutRequestStatus::Cancelled->value,
        ], true)) {
            return;
        }

        if ($request->status === RewardPayoutRequestStatus::Confirmed->value) {
            $recoveryExists = RewardRecovery::query()
                ->where('award_id', $award->getKey())
                ->where('payout_request_id', $request->id)
                ->where('kind', RewardRecoveryKind::Receivable)
                ->where('amount_minor', $request->amountMinor)
                ->where('currency', $request->currency)
                ->exists();

            if (($entryEvidence['reversal_prepared'] ?? null) !== true || ! $request->hasConfirmation || ! $recoveryExists) {
                throw new InvalidArgumentException(
                    'Refused: cash payout is confirmed; reverse through the recovery-aware fulfillment connector so recovery is prepared first.'
                );
            }

            return;
        }

        throw new InvalidArgumentException(
            'Refused: cash payout is [' . $request->status . ']; settle or cancel the payout before reversing or correcting the award.'
        );
    }

    /**
     * Cash fulfillment records an already confirmed payout with its operation
     * and confirmation timestamp. Manual payouts require independent operator
     * confirmation; reconciliation alone does not confirm them. External
     * backing references are optional rail-owned evidence.
     */
    private function fulfillCash(RewardAward $award, CarbonImmutable $decided): void
    {
        $request = app(RewardPayoutQueryApi::class)->forAward((string) $award->getKey(), lock: true);

        if ($request === null) {
            throw new InvalidArgumentException('Refused: cash fulfillment requires a confirmed payout request.');
        }

        if ($request->status !== RewardPayoutRequestStatus::Confirmed->value) {
            throw new InvalidArgumentException(
                'Refused: cash fulfillment requires a confirmed (paid) payout; current state is ['
                . $request->status . ']. Confirm or reconcile the payout first.'
            );
        }

        if (! $request->hasConfirmation) {
            throw new InvalidArgumentException(
                'Refused: cash fulfillment requires a confirmed payout timestamp and a payout operation.'
            );
        }
    }

    /**
     * Benefit fulfillment delegates to the bound benefit catalog adapter
     * (P6 scope). Until an adapter is bound, benefit fulfillment refuses
     * with explicit blockers — the award stays approved.
     */
    private function fulfillBenefit(RewardAward $award, CarbonImmutable $decided): void
    {
        if (! interface_exists(RewardBenefitCatalog::class) || ! app()->bound(RewardBenefitCatalog::class)) {
            throw new InvalidArgumentException(
                'Refused: benefit fulfillment requires the benefit catalog adapter; the award stays approved. '
                . 'Missing: benefit-fulfillment-adapter-missing'
            );
        }

        app(RewardBenefitCatalog::class)->fulfill(RewardAwardReadinessMapper::award($award), $decided);
    }

    private function reverseConsumedPoints(
        RewardAward $award,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        CarbonImmutable $decided,
    ): void {
        app(RewardPointsApi::class)->clawBack(
            (string) $award->getKey(),
            $actorType,
            $actorId,
            $actorRole,
            $reason,
            $decided,
            $this->reservationResolver,
        );
    }

    private function revokeFulfilledBadge(
        RewardAward $award,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        CarbonImmutable $decided,
    ): void {
        $badgeKey = $award->amount_snapshot['badge_key'] ?? null;

        if (! is_string($badgeKey) || $badgeKey === '') {
            return;
        }

        RevokeRewardBadgeAction::run(
            (string) $award->recipient_type,
            (string) $award->recipient_id,
            (string) $award->family_key,
            $badgeKey,
            $actorType,
            $actorId,
            $actorRole,
            $reason,
            $decided,
        );
    }

    /**
     * @param  array<string, mixed>  $amount
     */
    public static function frozenPointsExpiry(array $amount, CarbonImmutable $decided): ?CarbonImmutable
    {
        $absolute = $amount['expires_at'] ?? null;

        if (is_string($absolute) && $absolute !== '') {
            $expiry = CarbonImmutable::parse($absolute)->setTimezone('UTC');

            if (! $expiry->greaterThan($decided)) {
                throw new InvalidArgumentException('Frozen points expiry must be after fulfillment.');
            }

            return $expiry;
        }

        $days = $amount['expires_in_days'] ?? null;

        if (is_int($days)) {
            if ($days < 1 || $days > 3650) {
                throw new InvalidArgumentException('Frozen points expires_in_days must be 1..3650.');
            }

            return $decided->addDays($days);
        }

        return null;
    }
}
