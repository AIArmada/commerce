<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Actions;

use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Enums\RewardBadgeStatus;
use AIArmada\Rewards\Features\Entitlements\Models\RewardBadgeGrant;
use AIArmada\Rewards\Features\Entitlements\Persistence\RewardAwardGuard;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use AIArmada\Rewards\Support\RewardPointInput;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Private badge revocation. The latest active grant row flips to revoked
 * with actor/reason/timestamp; history is retained and a later re-grant
 * appends a fresh row. Revoking an already-revoked badge is a no-op.
 */
final readonly class RevokeRewardBadgeAction
{
    public function __construct(
        private RewardProgramLockApi $programs,
        private RewardGratitudePlanner $gratitudePlanner,
    ) {}

    use AsAction;

    public function handle(
        string $recipientType,
        string $recipientId,
        string $familyKey,
        string $badgeKey,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        ?CarbonInterface $revokedAt = null,
    ): ?RewardBadgeGrant {
        RewardPointInput::assertRecipient($recipientType, $recipientId);
        RewardPointInput::assertFamily($familyKey);
        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);
        RewardLedgerEntries::assertReason($reason);

        if (! in_array($actorRole, ['staff', 'admin', 'system'], true)) {
            throw new InvalidArgumentException('Badge revocation requires a staff/admin/system identity.');
        }

        if (preg_match('/^[a-z0-9][a-z0-9_\-]{0,63}$/', $badgeKey) !== 1) {
            throw new InvalidArgumentException('Badge key must be a 1..64 slug.');
        }

        $at = $revokedAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($revokedAt)->setTimezone('UTC');

        return DB::transaction(function () use (
            $recipientType,
            $recipientId,
            $familyKey,
            $badgeKey,
            $actorType,
            $actorId,
            $reason,
            $at,
        ): ?RewardBadgeGrant {
            $active = RewardBadgeGrant::query()
                ->where('recipient_type', $recipientType)
                ->where('recipient_id', $recipientId)
                ->where('family_key', $familyKey)
                ->where('badge_key', $badgeKey)
                ->where('status', RewardBadgeStatus::Granted)
                ->orderByDesc('seq')
                ->lockForUpdate()
                ->first();

            if (! $active instanceof RewardBadgeGrant) {
                return null;
            }

            if ($active->program_id !== null) {
                $this->programs->assertProgramInScopeWhenExists((string) $active->program_id);
            }

            if ($active->award_id !== null) {
                RewardAwardGuard::assertAwardInScopeWhenExists((string) $active->award_id);
            }

            $active->forceFill([
                'status' => RewardBadgeStatus::Revoked,
                'revoked_by_type' => $actorType,
                'revoked_by_id' => $actorId,
                'revoke_reason' => $reason,
                'revoked_at' => $at,
            ])->save();

            $this->gratitudePlanner->cancelPendingFor(
                $recipientType,
                $recipientId,
                'badge-revoked',
                $at,
            );

            return $active->refresh();
        });
    }
}
