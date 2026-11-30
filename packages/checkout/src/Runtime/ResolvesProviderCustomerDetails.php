<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

interface ResolvesProviderCustomerDetails
{
    /** @return array{name?: mixed, email?: mixed, phone?: mixed} */
    public function resolveProviderCustomerDetails(object $billable, ?string $provider = null): array;
}
