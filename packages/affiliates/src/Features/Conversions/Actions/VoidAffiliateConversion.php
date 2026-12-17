<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Events\AffiliateConversionReversed;
use AIArmada\Affiliates\Features\Conversions\Api\AcceptedExternalConversionAuthorization;
use AIArmada\Affiliates\Features\Conversions\Api\BudgetCommitmentGuard;
use AIArmada\Affiliates\Features\Conversions\Api\VerifiedServicePosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use InvalidArgumentException;
use RuntimeException;

/**
 * Settle a conversion as not payable, with correct money movement.
 *
 * Holding and approved conversions are rejected (holding/available
 * voided). Paid conversions route to reversal: the money left via
 * payout, so only a clawback leg recovers it. Terminal states are
 * idempotent no-ops.
 */
final readonly class VoidAffiliateConversion
{
    public function __construct(
        private ApplyConversionAccounting $accounting,
        private ReverseAffiliateConversion $reverser,
    ) {}

    /**
     * @return AffiliateConversion The reversal leg when the conversion was paid, otherwise the settled original.
     */
    public function handle(AffiliateConversion $conversion, string $reason): AffiliateConversion
    {
        return $conversion->getConnection()->transaction(function () use ($conversion, $reason): AffiliateConversion {
            $locked = AffiliateConversion::query()
                ->whereKey($conversion->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->conversion_type === 'adjustment') {
                throw new InvalidArgumentException('Reverse the original conversion, not its adjustment.');
            }

            if ($locked->origin === VerifiedServicePosting::SOURCE) {
                throw new InvalidArgumentException('Verified service refunds require the independent correction API.');
            }

            $locked->assertNotReservedByOpenPayout();

            if ($locked->status->equals(RejectedConversion::class)
                || $locked->status->equals(ReversedConversion::class)) {
                return $locked;
            }

            if ($locked->status->equals(PaidConversion::class)) {
                return $this->reverser->handle($locked, $reason);
            }

            if ($locked->accepted_external_leg_id !== null) {
                if (! app()->bound(AcceptedExternalConversionAuthorization::class)) {
                    throw new InvalidArgumentException('Accepted external correction authority is not configured.');
                }

                app(AcceptedExternalConversionAuthorization::class)->assertReversal($locked->accepted_external_leg_id, (string) $locked->affiliate_id, spl_object_id($locked->getConnection()));
            }

            $locked->assertNoOpenDependentPayouts();

            if ($locked->program_policy_version_id !== null && $locked->channel !== 'upline') {
                foreach ($locked->dependentUplines()->orderBy('id')->lockForUpdate()->get() as $upline) {
                    if (! $upline->status->equals(RejectedConversion::class) && ! $upline->status->equals(ReversedConversion::class)) {
                        $this->reverser->handle($upline, $reason);
                    }
                }
            }

            $previousStatus = $locked->status;
            if (! $locked->update(['status' => RejectedConversion::class])) {
                throw new RuntimeException('Conversion void was cancelled.');
            }

            $this->accounting->handle($locked, $previousStatus);
            app(BudgetCommitmentGuard::class)->releaseForConversion((string) $locked->getKey());
            $locked->getConnection()->afterCommit(function () use ($locked, $reason): void {
                event(new AffiliateConversionReversed(
                    origin: is_string($locked->origin) ? $locked->origin : null,
                    sourceScope: $locked->source_scope,
                    sourceRef: is_string($locked->source_ref) ? $locked->source_ref : null,
                    externalReference: is_string($locked->external_reference) ? $locked->external_reference : null,
                    reason: $reason,
                    eventType: $locked->event_type,
                ));
            });

            return $locked->refresh();
        }, attempts: 3);
    }
}
