<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\Checkout\Models\CheckoutSession;

/**
 * Optional extension for payment processors that maintain vaulted customer
 * identities on an external gateway and want checkout to freeze that ID
 * into each immutable payment attempt claim.
 */
interface ResolvesProviderCustomerInterface
{
    /**
     * Resolve the gateway's external customer identifier for the given billable subject.
     */
    public function resolveProviderCustomerId(
        object $billable,
        CheckoutSession $session,
        ?string $provider = null,
    ): ?string;
}
