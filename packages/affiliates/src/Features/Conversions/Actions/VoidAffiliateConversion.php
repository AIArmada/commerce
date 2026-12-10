<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Events\AffiliateConversionReversed;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use InvalidArgumentException;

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

            $locked->assertNotReservedByOpenPayout();

            if ($locked->status->equals(RejectedConversion::class)
                || $locked->status->equals(ReversedConversion::class)) {
                return $locked;
            }

            if ($locked->status->equals(PaidConversion::class)) {
                return $this->reverser->handle($locked, $reason);
            }

            $previousStatus = $locked->status;
            $locked->update(['status' => RejectedConversion::class]);

            $this->accounting->handle($locked, $previousStatus);
            $locked->getConnection()->afterCommit(function () use ($locked, $reason): void {
                event(new AffiliateConversionReversed(
                    origin: is_string($locked->origin) ? $locked->origin : null,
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
