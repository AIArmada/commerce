<?php

declare(strict_types=1);

namespace AIArmada\Checkout\EntryPoints\Listeners;

use AIArmada\Checkout\Actions\RedeemCheckoutVouchers;
use AIArmada\Checkout\Events\CheckoutCompleted;

final readonly class RedeemVouchersOnCheckoutCompleted
{
    public function handle(CheckoutCompleted $event): void
    {
        app(RedeemCheckoutVouchers::class)->handle($event->session);
    }
}
