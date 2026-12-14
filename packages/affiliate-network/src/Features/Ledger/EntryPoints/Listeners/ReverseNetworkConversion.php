<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners;

use AIArmada\AffiliateNetwork\Data\CommercialEventIdentity;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ReverseConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;

final class ReverseNetworkConversion
{
    public function __construct(
        private readonly LedgerApi $ledger,
        private readonly ReverseConversionLeg $reverseConversionLeg,
    ) {}

    public function handle(mixed $event): void
    {
        if (! is_object($event) || ! property_exists($event, 'eventType') || ! is_string($event->eventType)) {
            return;
        }

        $origin = property_exists($event, 'origin') ? $event->origin : null;
        $siteId = property_exists($event, 'sourceScope') ? $event->sourceScope : null;
        $externalReference = property_exists($event, 'externalReference') ? $event->externalReference : null;
        $reason = property_exists($event, 'reason') && is_string($event->reason) ? $event->reason : 'refund';

        if ($origin !== 'marketplace'
            || ! is_string($siteId) || $siteId === ''
            || ! is_string($externalReference) || $externalReference === '') {
            return;
        }

        $eventType = $event->eventType;
        $leg = $this->ledger->findLegByIdempotencyKeyUnscoped(CommercialEventIdentity::key($siteId, $externalReference, $eventType));

        if ($leg === null) {
            return;
        }

        $this->reverseConversionLeg->execute($leg->id, $reason);
    }
}
