<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Benefits\Actions;

use AIArmada\Rewards\Contracts\RewardBenefitCouponFulfillment;
use AIArmada\Rewards\Contracts\RewardRecipientResolver;
use AIArmada\Rewards\Data\RewardCouponTerms;
use AIArmada\Rewards\Data\RewardReservationSubmissionStatus;
use AIArmada\Rewards\Drivers\NullRewardBenefitCouponFulfillment;
use AIArmada\Rewards\Enums\RewardBenefitGrantStatus;
use AIArmada\Rewards\Enums\RewardBenefitStockKind;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitGrant;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitItem;
use AIArmada\Rewards\Features\Benefits\Persistence\RewardBenefitGuard;
use AIArmada\Rewards\Features\Benefits\Persistence\RewardBenefitStockLedger;
use AIArmada\Rewards\Features\Benefits\Queries\RewardCouponMapper;
use AIArmada\Rewards\Features\Points\Api\RewardPointsApi;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use AIArmada\Rewards\Support\RewardOperationKeys;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Fulfill a reserved grant: capture the held points, consume the held
 * stock, and issue exactly once.
 *
 * Manual adapter: the operator presents handoff evidence (who received
 * what, which reference) and the grant issues; the reservation closes as
 * delivered. Coupon adapter: the item's frozen fixed-value voucher terms
 * issue a recipient-bound single-use voucher into the recipient's wallet.
 * The external issuance runs outside every database transaction: a DURABLE
 * Issuing transition commits first, the idempotent coupon contract runs
 * second, and a short final transaction records stock, the captured
 * points, and Issued. A database failure after issuance leaves the grant
 * Issuing so a retry re-issues the same grant key and completes exactly
 * once; reversal/cancel flows refuse while issuance is in flight.
 */
final readonly class FulfillRewardBenefitAction
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $handoffEvidence
     */
    public function handle(
        RewardBenefitGrant | string $grant,
        array $handoffEvidence,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        ?CarbonInterface $decidedAt = null,
    ): RewardBenefitGrant {
        RewardBenefitGuard::findGrantOrFail($grant);

        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);

        if ($actorType !== 'user' || ! in_array($actorRole, ['staff', 'admin'], true)) {
            throw new InvalidArgumentException('Benefit fulfillment requires a staff/admin user identity.');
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
            return $this->fulfillCoupon($grantId, $actorType, $actorId, $actorRole, $handoffEvidence, $decided);
        }

        return DB::transaction(function () use ($grantId, $handoffEvidence, $actorType, $actorId, $actorRole, $decided): RewardBenefitGrant {
            $locked = $this->lockGrant($grantId);

            if ($locked->status === RewardBenefitGrantStatus::Issued) {
                return $locked;
            }

            if ($locked->status !== RewardBenefitGrantStatus::Reserved) {
                throw new InvalidArgumentException('Only reserved grants can be fulfilled.');
            }

            $item = $this->lockItem($locked);
            $this->assertItemFulfillable($item, $decided);

            $reference = mb_trim((string) ($handoffEvidence['handoff_reference'] ?? ''));

            if ($reference === '' || mb_strlen($reference) > 191) {
                throw new InvalidArgumentException('Manual fulfillment requires handoff_reference evidence of 1..191 characters.');
            }

            $this->consumeAndIssue($locked, $item, $reference, $handoffEvidence, $actorType, $actorId, $actorRole, $decided);

            return $locked->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $handoffEvidence
     */
    private function fulfillCoupon(
        string $grantId,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        array $handoffEvidence,
        CarbonImmutable $decided,
    ): RewardBenefitGrant {
        RewardLedgerEntries::assertOutsideTransaction('Coupon fulfillment');

        /** @var array{grant: RewardBenefitGrant, terms: RewardCouponTerms|null} $prepared */
        $prepared = DB::transaction(function () use ($grantId, $decided): array {
            $locked = $this->lockGrant($grantId);

            if ($locked->status === RewardBenefitGrantStatus::Issued) {
                return ['grant' => $locked, 'terms' => null];
            }

            if (! in_array($locked->status, [RewardBenefitGrantStatus::Reserved, RewardBenefitGrantStatus::Issuing], true)) {
                throw new InvalidArgumentException('Only reserved grants can be fulfilled.');
            }

            $item = $this->lockItem($locked);

            if ($locked->status === RewardBenefitGrantStatus::Reserved) {
                $this->assertItemFulfillable($item, $decided);
                $this->assertCouponAdapter();
                $this->assertCouponRecipient($locked);

                $terms = RewardCouponMapper::terms($item);
                $terms->assertValidVoucherTerms();

                $evidence = $locked->evidence ?? [];
                $evidence['fulfillment_started_at'] = $decided->toIso8601String();
                $evidence['coupon_terms'] = $terms->toSnapshot();

                $locked->forceFill([
                    'status' => RewardBenefitGrantStatus::Issuing,
                    'evidence' => $evidence,
                ])->save();

                return ['grant' => $locked->refresh(), 'terms' => $terms];
            }

            $frozen = $locked->evidence['coupon_terms'] ?? null;

            if (! is_array($frozen)) {
                throw new InvalidArgumentException('Coupon fulfillment is in flight without frozen voucher terms; refusing to re-issue mutable terms.');
            }

            $terms = RewardCouponTerms::fromSnapshot($frozen);
            $terms->assertValidVoucherTerms();

            return ['grant' => $locked, 'terms' => $terms];
        });

        if ($prepared['grant']->status === RewardBenefitGrantStatus::Issued) {
            return $prepared['grant'];
        }

        $terms = $prepared['terms'];

        if (! $terms instanceof RewardCouponTerms) {
            throw new InvalidArgumentException('Coupon fulfillment is missing its frozen terms.');
        }

        try {
            $externalRef = $this->issueCoupon($prepared['grant'], $terms, $decided);
        } catch (InvalidArgumentException $exception) {
            $this->releaseIssuingClaim($grantId);

            throw $exception;
        }

        return DB::transaction(function () use ($grantId, $externalRef, $handoffEvidence, $actorType, $actorId, $actorRole, $decided): RewardBenefitGrant {
            $locked = $this->lockGrant($grantId);

            if ($locked->status === RewardBenefitGrantStatus::Issued) {
                return $locked;
            }

            if ($locked->status !== RewardBenefitGrantStatus::Issuing) {
                throw new InvalidArgumentException('Coupon fulfillment is no longer in flight.');
            }

            $lockedItem = $this->lockItem($locked);

            $this->consumeAndIssue($locked, $lockedItem, $externalRef, $handoffEvidence, $actorType, $actorId, $actorRole, $decided);

            return $locked->refresh();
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

    private function assertItemFulfillable(RewardBenefitItem $item, CarbonImmutable $decided): void
    {
        if ($item->expires_at !== null && ! $item->expires_at->greaterThan($decided)) {
            throw new InvalidArgumentException('Benefit item has expired; expire or cancel the grant instead.');
        }
    }

    /**
     * @param  array<string, mixed>  $handoffEvidence
     */
    private function consumeAndIssue(
        RewardBenefitGrant $grant,
        RewardBenefitItem $item,
        string $externalRef,
        array $handoffEvidence,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        CarbonImmutable $decided,
    ): void {
        RewardBenefitStockLedger::append(
            RewardBenefitStockKind::Consume,
            RewardOperationKeys::bounded("stock-consume:{$grant->grant_key}"),
            (string) $item->getKey(),
            (int) $grant->quantity,
            (string) $grant->getKey(),
            $actorType,
            $actorId,
            $actorRole,
            $decided,
        );

        if ($grant->reservation_key !== null) {
            $this->captureReservation($grant, $decided, $actorType, $actorId, $externalRef);
        }

        $evidence = $grant->evidence ?? [];
        $evidence['fulfillment'] = $handoffEvidence;

        $grant->forceFill([
            'status' => RewardBenefitGrantStatus::Issued,
            'external_ref' => $externalRef,
            'evidence' => $evidence,
            'issued_at' => $decided,
        ])->save();
    }

    private function captureReservation(
        RewardBenefitGrant $grant,
        CarbonImmutable $decided,
        string $actorType,
        ?string $actorId,
        string $externalRef,
    ): void {
        app(RewardPointsApi::class)->capture(
            (string) $grant->reservation_key,
            (string) $grant->recipient_type,
            (string) $grant->recipient_id,
            RewardOperationKeys::bounded("capture:{$grant->reservation_key}"),
            RewardOperationKeys::bounded("benefit-fulfillment:{$grant->grant_key}"),
            $decided,
            $actorType,
            $actorId,
        );

        app(RewardPointsApi::class)->markSubmission(
            (string) $grant->reservation_key,
            (string) $grant->fulfillment_adapter === 'coupon'
                ? RewardReservationSubmissionStatus::Submitted->value
                : RewardReservationSubmissionStatus::Delivered->value,
            $externalRef,
            $decided,
        );
    }

    private function issueCoupon(
        RewardBenefitGrant $grant,
        RewardCouponTerms $terms,
        CarbonImmutable $decided,
    ): string {
        $this->assertCouponRecipient($grant);

        return app(RewardBenefitCouponFulfillment::class)->issue(RewardCouponMapper::grant($grant), $terms, $decided);
    }

    private function assertCouponAdapter(): void
    {
        if (app(RewardBenefitCouponFulfillment::class) instanceof NullRewardBenefitCouponFulfillment) {
            throw new InvalidArgumentException('Coupon fulfillment requires a bound RewardBenefitCouponFulfillment; non-coupon benefits are unaffected.');
        }
    }

    private function assertCouponRecipient(RewardBenefitGrant $grant): void
    {
        $allowed = RewardLedgerEntries::recipientTypes();

        if (! in_array((string) $grant->recipient_type, $allowed, true)) {
            throw new InvalidArgumentException('Coupon recipient type must be one of [' . implode(',', $allowed) . '].');
        }

        if (! app(RewardRecipientResolver::class)->exists((string) $grant->recipient_type, (string) $grant->recipient_id)) {
            throw new InvalidArgumentException('Coupon recipient is missing.');
        }
    }

    private function releaseIssuingClaim(string $grantId): void
    {
        DB::transaction(function () use ($grantId): void {
            $locked = $this->lockGrant($grantId);

            if ($locked->status !== RewardBenefitGrantStatus::Issuing) {
                return;
            }

            $locked->forceFill(['status' => RewardBenefitGrantStatus::Reserved])->save();
        });
    }
}
