<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Actions;

use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Enums\RewardBadgeStatus;
use AIArmada\Rewards\Features\Entitlements\Models\RewardBadgeGrant;
use AIArmada\Rewards\Features\Entitlements\Persistence\RewardAwardGuard;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Persistence\RewardUniqueViolation;
use AIArmada\Rewards\Support\RewardDeadlock;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use AIArmada\Rewards\Support\RewardPointInput;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Private badge grant. Idempotent while a grant row is active; a revoked
 * badge keeps its history and a later re-grant appends a new seq row.
 * Grants are per-recipient and never public. Concurrent first-grants
 * collapse onto the winner instead of minting duplicate rows.
 */
final readonly class GrantRewardBadgeAction
{
    use AsAction;

    /**
     * @param  array<string, mixed>|null  $evidence
     */
    public function handle(
        string $recipientType,
        string $recipientId,
        string $familyKey,
        string $badgeKey,
        ?string $programId,
        ?string $awardId,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        ?array $evidence = null,
        ?CarbonInterface $grantedAt = null,
    ): RewardBadgeGrant {
        RewardPointInput::assertRecipient($recipientType, $recipientId);
        RewardPointInput::assertFamily($familyKey);
        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);
        RewardLedgerEntries::assertReason($reason);

        if (preg_match('/^[a-z0-9][a-z0-9_\-]{0,63}$/', $badgeKey) !== 1) {
            throw new InvalidArgumentException('Badge key must be a 1..64 slug.');
        }

        if (! in_array($actorRole, ['staff', 'admin', 'system'], true)) {
            throw new InvalidArgumentException('Badge grants require a staff/admin/system identity.');
        }

        foreach (['program' => $programId, 'award' => $awardId] as $label => $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new InvalidArgumentException("{$label} id must be a UUID.");
            }
        }

        if ($programId !== null) {
            app(RewardProgramLockApi::class)->assertProgramInScope($programId);
        }

        if ($awardId !== null) {
            RewardAwardGuard::findAwardOrFail($awardId);
        }

        $at = $grantedAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($grantedAt)->setTimezone('UTC');

        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                return DB::transaction(fn (): RewardBadgeGrant => $this->attempt(
                    $recipientType,
                    $recipientId,
                    $familyKey,
                    $badgeKey,
                    $programId,
                    $awardId,
                    $actorType,
                    $actorId,
                    $reason,
                    $evidence,
                    $at,
                ));
            } catch (QueryException $exception) {
                // A concurrent grant won this seq, or a deadlock victim lost
                // the insert race; retry so the attempt collapses onto the
                // active row (catch outside the transaction, PostgreSQL-safe).
                if ($attempt >= 3 || (! RewardUniqueViolation::matches($exception) && ! RewardDeadlock::matches($exception))) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $evidence
     */
    private function attempt(
        string $recipientType,
        string $recipientId,
        string $familyKey,
        string $badgeKey,
        ?string $programId,
        ?string $awardId,
        string $actorType,
        ?string $actorId,
        string $reason,
        ?array $evidence,
        CarbonImmutable $at,
    ): RewardBadgeGrant {
        $active = RewardBadgeGrant::query()
            ->where('recipient_type', $recipientType)
            ->where('recipient_id', $recipientId)
            ->where('family_key', $familyKey)
            ->where('badge_key', $badgeKey)
            ->where('status', RewardBadgeStatus::Granted)
            ->orderByDesc('seq')
            ->lockForUpdate()
            ->first();

        if ($active instanceof RewardBadgeGrant) {
            return $active;
        }

        $seq = (int) (RewardBadgeGrant::query()
            ->where('recipient_type', $recipientType)
            ->where('recipient_id', $recipientId)
            ->where('family_key', $familyKey)
            ->where('badge_key', $badgeKey)
            ->orderByDesc('seq')
            ->lockForUpdate()
            ->value('seq') ?? 0) + 1;

        $grant = RewardBadgeGrant::query()->create([
            'recipient_type' => $recipientType,
            'recipient_id' => $recipientId,
            'family_key' => $familyKey,
            'badge_key' => $badgeKey,
            'seq' => $seq,
            'program_id' => $programId,
            'award_id' => $awardId,
            'status' => RewardBadgeStatus::Granted,
            'granted_by_type' => $actorType,
            'granted_by_id' => $actorId,
            'grant_reason' => $reason,
            'evidence' => $evidence,
            'granted_at' => $at,
            'revoked_by_type' => null,
            'revoked_by_id' => null,
            'revoke_reason' => null,
            'revoked_at' => null,
        ]);

        // A fresh badge grant plans the recipient's delayed digest in
        // the same atomic unit; replays return the stored grant above
        // without replanning. Opted-out recipients yield no slot.
        try {
            app(RewardGratitudePlanner::class)->planFor($recipientType, $recipientId, ['badges'], $at);
        } catch (InvalidArgumentException) {
            // No slot for this recipient; the grant stands.
        }

        return $grant;
    }
}
