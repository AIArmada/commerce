<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Benefits\Actions;

use AIArmada\Rewards\Contracts\RewardBenefitCouponFulfillment;
use AIArmada\Rewards\Enums\RewardBenefitGrantStatus;
use AIArmada\Rewards\Enums\RewardBenefitStockKind;
use AIArmada\Rewards\Exceptions\RewardCouponRevocationRejected;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitGrant;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitItem;
use AIArmada\Rewards\Features\Benefits\Persistence\RewardBenefitGuard;
use AIArmada\Rewards\Features\Benefits\Persistence\RewardBenefitStockLedger;
use AIArmada\Rewards\Features\Benefits\Queries\RewardCouponMapper;
use AIArmada\Rewards\Features\Points\Api\RewardPointsApi;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Revoke an issued-but-unused grant: restore once, never resurrect.
 *
 * Coupon grants revoke only when no canonical usage row exists for the
 * issued code; the voucher is expired so the wallet entry dies with the
 * grant. The external revocation runs outside every database transaction:
 * a durable Revoking transition commits first, the coupon contract runs
 * second, and a short final transaction restocks, refunds the captured
 * points, and closes as Revoked. A definitive coupon rejection (already used
 * or missing) releases a Revoking claim back to Issued so the grant can be
 * consumed or recovered instead of stranding; transient/adapter failures
 * leave Revoking for an exact retry. Manual grants require recorded recall
 * evidence and never leave the database.
 */
final readonly class RevokeRewardBenefitGrantAction
{
    public function __construct(
        private RewardBenefitCouponFulfillment $couponFulfillment,
        private RewardPointsApi $points,
    ) {}

    use AsAction;

    public function handle(
        RewardBenefitGrant | string $grant,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        ?CarbonInterface $decidedAt = null,
    ): RewardBenefitGrant {
        RewardBenefitGuard::findGrantOrFail($grant);

        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);
        RewardLedgerEntries::assertReason($reason);

        if ($actorType !== 'user' || ! in_array($actorRole, ['staff', 'admin'], true)) {
            throw new InvalidArgumentException('Grant revocation requires a staff/admin user identity.');
        }

        $grantId = $grant instanceof RewardBenefitGrant ? (string) $grant->getKey() : $grant;
        $decided = $decidedAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($decidedAt)->setTimezone('UTC');

        $pre = RewardBenefitGrant::query()->whereKey($grantId)->first();

        if (! $pre instanceof RewardBenefitGrant) {
            throw new InvalidArgumentException('Unknown reward benefit grant.');
        }

        if ((string) $pre->fulfillment_adapter === 'coupon') {
            RewardLedgerEntries::assertOutsideTransaction('Coupon revocation');

            if ($pre->status === RewardBenefitGrantStatus::Revoked) {
                return $pre;
            }
        }

        if ((string) $pre->fulfillment_adapter !== 'coupon') {
            return DB::transaction(function () use ($grantId, $reason, $decided, $actorType, $actorId, $actorRole): RewardBenefitGrant {
                $locked = $this->lockGrant($grantId);

                if ($locked->status === RewardBenefitGrantStatus::Revoked) {
                    return $locked;
                }

                if ($locked->status !== RewardBenefitGrantStatus::Issued) {
                    throw new InvalidArgumentException('Only issued grants can be revoked.');
                }

                $item = $this->lockItem($locked);
                $this->assertManualRecall($locked);

                $this->restoreAndRevoke($locked, $item, $reason, $decided, $actorType, $actorId, $actorRole);

                return $locked->refresh();
            });
        }

        try {
            $this->couponFulfillment->assertRevocable(RewardCouponMapper::grant($pre));
        } catch (RewardCouponRevocationRejected $exception) {
            $this->releaseRejectedClaim($grantId, $exception, $decided);

            throw $exception;
        }

        $prepared = DB::transaction(function () use ($grantId): RewardBenefitGrant {
            $locked = $this->lockGrant($grantId);

            if ($locked->status === RewardBenefitGrantStatus::Revoked || $locked->status === RewardBenefitGrantStatus::Revoking) {
                return $locked;
            }

            if ($locked->status !== RewardBenefitGrantStatus::Issued) {
                throw new InvalidArgumentException('Only issued grants can be revoked.');
            }

            $this->lockItem($locked);

            $locked->forceFill(['status' => RewardBenefitGrantStatus::Revoking])->save();

            return $locked->refresh();
        });

        if ($prepared->status === RewardBenefitGrantStatus::Revoked) {
            return $prepared;
        }

        try {
            $this->couponFulfillment->revoke(RewardCouponMapper::grant($prepared));
        } catch (RewardCouponRevocationRejected $exception) {
            $this->releaseRejectedClaim($grantId, $exception, $decided);

            throw $exception;
        }

        return DB::transaction(function () use ($grantId, $reason, $decided, $actorType, $actorId, $actorRole): RewardBenefitGrant {
            $locked = $this->lockGrant($grantId);

            if ($locked->status === RewardBenefitGrantStatus::Revoked) {
                return $locked;
            }

            if ($locked->status !== RewardBenefitGrantStatus::Revoking) {
                throw new InvalidArgumentException('Coupon revocation is no longer in flight.');
            }

            $item = $this->lockItem($locked);
            $this->restoreAndRevoke($locked, $item, $reason, $decided, $actorType, $actorId, $actorRole);

            return $locked->refresh();
        });
    }

    private function releaseRejectedClaim(
        string $grantId,
        RewardCouponRevocationRejected $exception,
        CarbonImmutable $decided,
    ): void {
        DB::transaction(function () use ($grantId, $exception, $decided): void {
            $locked = $this->lockGrant($grantId);

            if ($locked->status !== RewardBenefitGrantStatus::Revoking) {
                return;
            }

            $evidence = $locked->evidence ?? [];
            $evidence['revocation_rejection'] = [
                'reason' => $exception->getMessage(),
                'rejected_at' => $decided->toIso8601String(),
            ];

            $locked->forceFill([
                'status' => RewardBenefitGrantStatus::Issued,
                'evidence' => $evidence,
            ])->save();
        });
    }

    private function lockGrant(string $grantId): RewardBenefitGrant
    {
        $locked = RewardBenefitGrant::query()->whereKey($grantId)->lockForUpdate()->first();

        if (! $locked instanceof RewardBenefitGrant) {
            throw new InvalidArgumentException('Unknown reward benefit grant.');
        }

        return $locked;
    }

    private function lockItem(RewardBenefitGrant $grant): RewardBenefitItem
    {
        return RewardBenefitItem::query()->whereKey((string) $grant->item_id)->lockForUpdate()->firstOrFail();
    }

    private function assertManualRecall(RewardBenefitGrant $grant): void
    {
        $evidence = $grant->evidence ?? [];
        $recall = mb_trim((string) ($evidence['recall_reference'] ?? ''));

        if ($recall === '') {
            throw new InvalidArgumentException('Manual revocation requires recall_reference evidence on the grant; record the recall first.');
        }
    }

    private function restoreAndRevoke(
        RewardBenefitGrant $grant,
        RewardBenefitItem $item,
        string $reason,
        CarbonImmutable $decided,
        string $actorType,
        ?string $actorId,
        string $actorRole,
    ): void {
        RewardBenefitStockLedger::append(
            RewardBenefitStockKind::Restock,
            "stock-restock:{$grant->grant_key}",
            (string) $item->getKey(),
            (int) $grant->quantity,
            (string) $grant->getKey(),
            $actorType,
            $actorId,
            $actorRole,
            $decided,
        );

        if ($grant->reservation_key !== null) {
            $this->refundCapture($grant, $reason, $decided, $actorType, $actorId);
        }

        $evidence = $grant->evidence ?? [];
        $evidence['revocation'] = ['reason' => $reason, 'revoked_at' => $decided->toIso8601String()];

        $grant->forceFill([
            'status' => RewardBenefitGrantStatus::Revoked,
            'evidence' => $evidence,
            'revoked_at' => $decided,
        ])->save();
    }

    private function refundCapture(
        RewardBenefitGrant $grant,
        string $reason,
        CarbonImmutable $decided,
        string $actorType,
        ?string $actorId,
    ): void {
        $captureKey = "capture:{$grant->reservation_key}";

        $this->points->refundCapture(
            (string) $grant->reservation_key,
            (string) $grant->recipient_type,
            (string) $grant->recipient_id,
            $captureKey,
            "refund:{$captureKey}:revoke",
            "benefit-revoke:{$reason}",
            $decided,
            $actorType,
            $actorId,
        );
    }
}
