<?php

declare(strict_types=1);

namespace AIArmada\Checkout\EntryPoints\Listeners;

use AIArmada\Checkout\EntryPoints\Jobs\RedeemCheckoutVouchersJob;
use AIArmada\Checkout\Events\CheckoutCompleted;

final class RedeemVouchersOnCheckoutCompleted
{
    public function handle(CheckoutCompleted $event): void
    {
        $session = $event->session;
        $commitments = $session->discount_data['commitments'] ?? [];

        foreach (is_array($commitments) ? $commitments : [] as $commitment) {
            if (is_array($commitment) && ($commitment['provider_key'] ?? null) === 'vouchers') {
                RedeemCheckoutVouchersJob::dispatch(
                    sessionId: (string) $session->getKey(),
                    ownerType: $session->owner_type,
                    ownerId: $session->owner_id,
                    ownerIsGlobal: $session->owner_type === null && $session->owner_id === null,
                )->afterCommit();

                return;
            }
        }
    }
}
