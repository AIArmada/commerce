<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Contracts;

/**
 * Contract for customer representations across gateways.
 */
interface CustomerContract
{
    /**
     * Get the customer ID in the gateway.
     */
    public function id(): string;

    public function email(): ?string;

    public function name(): ?string;

    public function phone(): ?string;

    /**
     * Get the customer address.
     *
     * @return array<string, mixed>|null
     */
    public function address(): ?array;

    public function gateway(): string;

    /**
     * Get the raw customer data from the gateway.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array;

    public function asGatewayCustomer(): mixed;
}
