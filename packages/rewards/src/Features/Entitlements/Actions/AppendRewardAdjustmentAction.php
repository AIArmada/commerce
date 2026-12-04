<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Actions;

use AIArmada\Rewards\Enums\RewardAdjustmentKind;
use AIArmada\Rewards\Enums\RewardAdjustmentStatus;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAdjustment;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAppeal;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Persistence\RewardAwardGuard;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Persistence\RewardUniqueViolation;
use AIArmada\Rewards\Support\RewardDeadlock;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use AIArmada\Rewards\Support\RewardOperationKeys;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Append-only override/adjustment/dispute evidence.
 *
 * Idempotent by operation key. Every adjustment attaches to an award, an
 * appeal, or a prior adjustment — free-floating adjustments are refused.
 * Resolution records the resolver and reason without rewriting the opening
 * evidence; the resolver must differ from the opener wherever both
 * identities are supplied.
 */
final readonly class AppendRewardAdjustmentAction
{
    use AsAction;

    /**
     * @param  array<string, mixed>|null  $amountSnapshot
     * @param  array<string, mixed>|null  $evidence
     */
    public function handle(
        RewardAdjustmentKind | string $kind,
        ?string $awardId,
        ?string $appealId,
        ?string $linkedAdjustmentId,
        string $operationKey,
        ?array $amountSnapshot,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        ?array $evidence = null,
        ?CarbonInterface $openedAt = null,
    ): RewardAdjustment {
        $kindEnum = $kind instanceof RewardAdjustmentKind ? $kind : RewardAdjustmentKind::tryFrom($kind);

        if (! $kindEnum instanceof RewardAdjustmentKind) {
            throw new InvalidArgumentException('Unknown adjustment kind.');
        }

        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);
        RewardLedgerEntries::assertReason($reason);
        RewardOperationKeys::assertValid($operationKey);

        foreach (['award' => $awardId, 'appeal' => $appealId, 'linked adjustment' => $linkedAdjustmentId] as $label => $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new InvalidArgumentException("{$label} id must be a UUID.");
            }
        }

        if ($awardId === null && $appealId === null && $linkedAdjustmentId === null) {
            throw new InvalidArgumentException('Adjustments must attach to an award, an appeal, or a prior adjustment.');
        }

        if ($awardId !== null) {
            RewardAwardGuard::assertAwardInScopeWhenExists($awardId);
        }

        if ($appealId !== null) {
            RewardAwardGuard::assertAppealInScopeWhenExists($appealId);
        }

        if ($linkedAdjustmentId !== null) {
            $this->assertAdjustmentChainInScope($linkedAdjustmentId);
        }

        $at = $openedAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($openedAt)->setTimezone('UTC');

        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                return DB::transaction(fn (): RewardAdjustment => $this->attempt(
                    $kindEnum,
                    $awardId,
                    $appealId,
                    $linkedAdjustmentId,
                    $operationKey,
                    $amountSnapshot,
                    $actorType,
                    $actorId,
                    $actorRole,
                    $reason,
                    $evidence,
                    $at,
                ));
            } catch (QueryException $exception) {
                // Deadlock victims retry; every catch sits outside the
                // transaction (PostgreSQL-safe). A concurrent same-key
                // adjustment that won collapses the replay onto the winner.
                if (RewardDeadlock::matches($exception) && $attempt < 3) {
                    continue;
                }

                if (! RewardUniqueViolation::matches($exception)) {
                    throw $exception;
                }

                $winner = RewardAdjustment::query()->where('operation_key', $operationKey)->first();

                if ($winner instanceof RewardAdjustment) {
                    self::assertReplayBinds($winner, $kindEnum, $awardId, $appealId, $linkedAdjustmentId, $amountSnapshot);

                    return $winner;
                }

                throw $exception;
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $amountSnapshot
     * @param  array<string, mixed>|null  $evidence
     */
    private function attempt(
        RewardAdjustmentKind $kindEnum,
        ?string $awardId,
        ?string $appealId,
        ?string $linkedAdjustmentId,
        string $operationKey,
        ?array $amountSnapshot,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        ?array $evidence,
        CarbonImmutable $at,
    ): RewardAdjustment {
        $existing = RewardAdjustment::query()->where('operation_key', $operationKey)->first();

        if ($existing instanceof RewardAdjustment) {
            self::assertReplayBinds($existing, $kindEnum, $awardId, $appealId, $linkedAdjustmentId, $amountSnapshot);

            return $existing;
        }

        return RewardAdjustment::query()->create([
            'award_id' => $awardId,
            'appeal_id' => $appealId,
            'linked_adjustment_id' => $linkedAdjustmentId,
            'kind' => $kindEnum,
            'status' => RewardAdjustmentStatus::Open,
            'operation_key' => $operationKey,
            'amount_snapshot' => $amountSnapshot,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'actor_role' => $actorRole,
            'reason' => $reason,
            'evidence' => $evidence,
            'resolved_by_type' => null,
            'resolved_by_id' => null,
            'resolve_reason' => null,
            'opened_at' => $at,
            'resolved_at' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $amountSnapshot
     */
    public static function assertReplayBinds(
        RewardAdjustment $existing,
        RewardAdjustmentKind $kind,
        ?string $awardId,
        ?string $appealId,
        ?string $linkedAdjustmentId,
        ?array $amountSnapshot,
    ): void {
        if ($existing->kind !== $kind
            || ($existing->award_id === null ? null : (string) $existing->award_id) !== $awardId
            || ($existing->appeal_id === null ? null : (string) $existing->appeal_id) !== $appealId
            || ($existing->linked_adjustment_id === null ? null : (string) $existing->linked_adjustment_id) !== $linkedAdjustmentId
            || self::normalizeSnapshot($existing->amount_snapshot) !== self::normalizeSnapshot($amountSnapshot)
        ) {
            throw new InvalidArgumentException('Adjustment operation key is already bound to different terms; supply a fresh key.');
        }
    }

    private static function normalizeSnapshot(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::normalizeSnapshot(...), $value);
    }

    /**
     * Check every existing attachment in a chain, not just its first row.
     * Missing historical references remain permitted; cycles fail closed.
     */
    private function assertAdjustmentChainInScope(string $adjustmentId): void
    {
        $visited = [];
        $awardIds = [];
        $appealIds = [];

        while (true) {
            if (isset($visited[$adjustmentId])) {
                throw new InvalidArgumentException('Reward adjustment links contain a cycle.');
            }

            if (count($visited) >= 64) {
                throw new InvalidArgumentException('Reward adjustment chain exceeds the maximum depth of 64.');
            }

            $visited[$adjustmentId] = true;
            $adjustment = RewardAdjustment::query()->whereKey($adjustmentId)->first();

            if (! $adjustment instanceof RewardAdjustment) {
                break;
            }

            if ($adjustment->award_id !== null) {
                $awardIds[(string) $adjustment->award_id] = true;
            }

            if ($adjustment->appeal_id !== null) {
                $appealIds[(string) $adjustment->appeal_id] = true;
            }

            if ($adjustment->linked_adjustment_id === null) {
                break;
            }

            $adjustmentId = $adjustment->linked_adjustment_id;
        }

        if ($appealIds !== []) {
            $appeals = RewardAppeal::query()
                ->whereIn('id', array_keys($appealIds))
                ->get(['id', 'award_id']);

            foreach ($appeals as $appeal) {
                $awardIds[(string) $appeal->award_id] = true;
            }
        }

        if ($awardIds === []) {
            return;
        }

        $programs = RewardAward::query()
            ->whereIn('id', array_keys($awardIds))
            ->pluck('program_id')
            ->filter()
            ->unique();

        foreach ($programs as $programId) {
            app(RewardProgramLockApi::class)->assertProgramInScope((string) $programId);
        }
    }

    public function resolve(
        RewardAdjustment | string $adjustment,
        string $resolvedByType,
        ?string $resolvedById,
        string $resolvedByRole,
        string $resolveReason,
        ?CarbonInterface $resolvedAt = null,
    ): RewardAdjustment {
        RewardLedgerEntries::assertActor($resolvedByType, $resolvedById, $resolvedByRole);
        RewardLedgerEntries::assertReason($resolveReason);

        if (! in_array($resolvedByRole, ['staff', 'admin', 'system'], true)) {
            throw new InvalidArgumentException('Adjustment resolution requires a staff/admin/system identity.');
        }

        $at = $resolvedAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($resolvedAt)->setTimezone('UTC');

        $adjustmentId = $adjustment instanceof RewardAdjustment ? (string) $adjustment->getKey() : $adjustment;

        return DB::transaction(function () use (
            $adjustmentId,
            $resolvedByType,
            $resolvedById,
            $resolveReason,
            $at,
        ): RewardAdjustment {
            $locked = RewardAdjustment::query()->whereKey($adjustmentId)->lockForUpdate()->first();

            if (! $locked instanceof RewardAdjustment) {
                throw new InvalidArgumentException('Unknown reward adjustment.');
            }

            $this->assertAdjustmentChainInScope($adjustmentId);

            if ($locked->status === RewardAdjustmentStatus::Resolved) {
                return $locked;
            }

            if ($resolvedById !== null && $locked->actor_id !== null && $resolvedById === (string) $locked->actor_id) {
                throw new InvalidArgumentException('The opener cannot resolve their own adjustment.');
            }

            $locked->forceFill([
                'status' => RewardAdjustmentStatus::Resolved,
                'resolved_by_type' => $resolvedByType,
                'resolved_by_id' => $resolvedById,
                'resolve_reason' => $resolveReason,
                'resolved_at' => $at,
            ])->save();

            return $locked->refresh();
        });
    }
}
