<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Events\AffiliateConversionReversed;
use AIArmada\Affiliates\Features\Conversions\Api\AcceptedExternalConversionAuthorization;
use AIArmada\Affiliates\Features\Conversions\Api\BudgetCommitmentGuard;
use AIArmada\Affiliates\Features\Conversions\Api\VerifiedServicePosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;

/**
 * Reverse a conversion: refunds, chargebacks, clawbacks.
 *
 * Money moves on the original's transition (holding/available void, or
 * clawback past zero for paid conversions). The compensating leg
 * carries the negated commission as an audit record only — creation
 * accounting ignores Reversed rows, so nothing double-counts.
 *
 * One reversal per conversion: re-entry returns the existing
 * companion leg without moving money again.
 */
final readonly class ReverseAffiliateConversion
{
    public function __construct(
        private ApplyConversionAccounting $accounting,
    ) {}

    public function handle(AffiliateConversion $conversion, string $reason): AffiliateConversion
    {
        return $conversion->getConnection()->transaction(function () use ($conversion, $reason): AffiliateConversion {
            $locked = AffiliateConversion::forOwner()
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

            if ($locked->status->equals(ReversedConversion::class)) {
                return $this->findCompanionLeg($locked) ?? $locked->refresh();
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
                        $this->handle($upline, $reason);
                    }
                }
            }

            $previousStatus = $locked->status;

            $children = AffiliateConversion::query()
                ->where('parent_conversion_id', $locked->getKey())
                ->where('conversion_type', 'adjustment')
                ->whereIn('status', ['pending', 'qualified', 'approved', 'paid'])
                ->where('owner_type', $locked->owner_type)
                ->where('owner_id', $locked->owner_id)
                ->where('payer_reference', $locked->payer_reference)
                ->where('commission_currency', $locked->commission_currency)
                ->where('affiliate_id', $locked->affiliate_id)
                ->lockForUpdate()
                ->get();

            foreach ($children as $child) {
                $child->assertNotReservedByOpenPayout();
            }

            $netCommission = (int) $locked->commission_minor + (int) $children->sum('commission_minor');

            $reversedAt = CarbonImmutable::now();

            if ($netCommission === 0) {
                if (! $locked->update(['status' => ReversedConversion::class, 'reversed_at' => $reversedAt])) {
                    throw new RuntimeException('Conversion reversal was cancelled.');
                }
                $this->accounting->handle($locked, $previousStatus);
                app(BudgetCommitmentGuard::class)->releaseForConversion((string) $locked->getKey());
                $this->dispatchReversed($locked, $reason);

                return $locked->refresh();
            }

            $reversal = $this->findOrCreateLeg($locked, $reason, $netCommission, $reversedAt);

            if (! $locked->update(['status' => ReversedConversion::class, 'reversed_at' => $reversedAt])) {
                throw new RuntimeException('Conversion reversal was cancelled.');
            }

            $this->accounting->handle($locked, $previousStatus);
            app(BudgetCommitmentGuard::class)->releaseForConversion((string) $locked->getKey());
            $this->dispatchReversed($locked, $reason);

            return $reversal;
        }, attempts: 3);
    }

    private function findOrCreateLeg(AffiliateConversion $conversion, string $reason, int $netCommission, CarbonImmutable $reversedAt): AffiliateConversion
    {
        $idempotencyKey = hash('sha256', implode('|', [
            'reversal',
            (string) $conversion->getKey(),
            $reason,
        ]));

        $existing = AffiliateConversion::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing instanceof AffiliateConversion) {
            return $existing;
        }

        $reversal = new AffiliateConversion;
        if (! $reversal->forceFill([
            'idempotency_key' => $idempotencyKey,
            'affiliate_id' => $conversion->affiliate_id,
            'affiliate_code' => $conversion->affiliate_code,
            'affiliate_program_id' => $conversion->affiliate_program_id,
            'participation_grant_id' => $conversion->participation_grant_id,
            'accepted_external_leg_id' => $conversion->accepted_external_leg_id,
            'affiliate_link_id' => $conversion->affiliate_link_id,
            'affiliate_promotion_code_id' => $conversion->affiliate_promotion_code_id,
            'source_scope' => $conversion->source_scope,
            'source_ref' => $conversion->source_ref,
            'external_reference' => $conversion->external_reference,
            'conversion_type' => 'reversal',
            'parent_conversion_id' => $conversion->getKey(),
            'event_type' => $conversion->event_type,
            'subtotal_minor' => 0,
            'value_minor' => 0,
            'commission_minor' => -$netCommission,
            'commission_currency' => $conversion->commission_currency,
            'status' => ReversedConversion::class,
            'reversed_at' => $reversedAt,
            'origin' => $conversion->origin,
            'metadata' => array_merge($conversion->metadata ?? [], [
                'reverses_id' => (string) $conversion->getKey(),
                'reversal_reason' => $reason,
            ]),
            'owner_type' => $conversion->owner_type,
            'owner_id' => $conversion->owner_id,
            'occurred_at' => $reversedAt,
        ])->save()) {
            throw new RuntimeException('Conversion reversal companion creation was cancelled.');
        }

        return $reversal;
    }

    private function findCompanionLeg(AffiliateConversion $conversion): ?AffiliateConversion
    {
        return AffiliateConversion::query()
            ->where('conversion_type', 'reversal')
            ->where('parent_conversion_id', $conversion->getKey())
            ->first();
    }

    private function dispatchReversed(AffiliateConversion $conversion, string $reason): void
    {
        $conversion->getConnection()->afterCommit(function () use ($conversion, $reason): void {
            event(new AffiliateConversionReversed(
                origin: is_string($conversion->origin) ? $conversion->origin : null,
                sourceScope: $conversion->source_scope,
                sourceRef: is_string($conversion->source_ref) ? $conversion->source_ref : null,
                externalReference: is_string($conversion->external_reference) ? $conversion->external_reference : null,
                reason: $reason,
                eventType: $conversion->event_type,
            ));
        });
    }
}
