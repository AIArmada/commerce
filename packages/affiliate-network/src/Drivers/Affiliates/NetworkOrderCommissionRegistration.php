<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\FinalizeNetworkAttribution;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\RecordProvisionalNetworkConversion;
use AIArmada\Affiliates\Features\Conversions\Api\OrderCommissionRegistration;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use Illuminate\Support\Facades\Event;

final readonly class NetworkOrderCommissionRegistration implements OrderCommissionRegistration
{
    public function __construct(private OrderCommissionRegistration $registration) {}

    public function register(): void
    {
        if (! config('affiliate-network.checkout.enabled', false)
            || ! config('affiliate-network.checkout.listen_for_orders', true)) {
            $this->registration->register();

            return;
        }

        Event::listen(CommissionAttributionRequired::class, RecordProvisionalNetworkConversion::class);
        $this->registration->register();
        Event::listen(CommissionAttributionRequired::class, FinalizeNetworkAttribution::class);
    }
}
