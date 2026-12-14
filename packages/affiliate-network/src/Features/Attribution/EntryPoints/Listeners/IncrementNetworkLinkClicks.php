<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\EntryPoints\Listeners;

use AIArmada\AffiliateNetwork\Features\Attribution\Actions\IncrementLinkClicks;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\Links\Events\LinkClicked;

final class IncrementNetworkLinkClicks
{
    public function __construct(
        private readonly IncrementLinkClicks $incrementLinkClicks,
    ) {}

    public function handle(LinkClicked $event): void
    {
        if ($event->click->is_bot) {
            return;
        }

        if ($event->link->subject_type !== (new AffiliateOfferLink)->getMorphClass()) {
            if ($event->link->subject_id !== null) {
                AffiliateOfferLink::query()->withoutGlobalScopes()
                    ->where('link_id', $event->link->getKey())
                    ->where('canonical_tracking_link_id', $event->link->subject_id)
                    ->where('clicks', '<', $event->link->human_clicks)
                    ->update(['clicks' => $event->link->human_clicks]);
            }

            return;
        }

        $this->incrementLinkClicks->execute((string) $event->link->subject_id);
    }
}
