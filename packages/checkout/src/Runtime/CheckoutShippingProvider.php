<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\Checkout\Models\CheckoutSession;

interface CheckoutShippingProvider
{
    /** @return array<array<string, mixed>> */
    public function getRates(CheckoutSession $session): array;

    public function hasJntIntegration(): bool;

    /**
     * @param  array<string, mixed>  $selectedRate
     * @return array<string, mixed>
     */
    public function getJntShippingData(CheckoutSession $session, array $selectedRate): array;
}
