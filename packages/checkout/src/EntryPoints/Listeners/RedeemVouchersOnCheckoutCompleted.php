<?php

declare(strict_types=1);

namespace AIArmada\Checkout\EntryPoints\Listeners;

use AIArmada\Checkout\Actions\RedeemCheckoutVouchers;
use AIArmada\Checkout\Events\CheckoutCompleted;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

final class RedeemVouchersOnCheckoutCompleted implements ShouldQueueAfterCommit
{
    public int $tries = 5;

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30, 120, 300];
    }

    public function shouldQueue(CheckoutCompleted $event): bool
    {
        $commitments = $event->session->discount_data['commitments'] ?? [];

        foreach (is_array($commitments) ? $commitments : [] as $commitment) {
            if (is_array($commitment) && ($commitment['provider_key'] ?? null) === 'vouchers') {
                return true;
            }
        }

        return false;
    }

    public function handle(CheckoutCompleted $event): void
    {
        if (! $this->shouldQueue($event)) {
            return;
        }

        $session = $event->session;
        $owner = OwnerContext::fromTypeAndIdOrFail($session->owner_type, $session->owner_id);

        OwnerContext::withOwner($owner, static fn () => app(RedeemCheckoutVouchers::class)->handle($session));
    }
}
