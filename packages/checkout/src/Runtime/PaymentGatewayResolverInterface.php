<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

interface PaymentGatewayResolverInterface
{
    public function resolve(?string $gateway = null): PaymentProcessorInterface;

    /**
     * Get all available payment processors.
     *
     * @return array<string, PaymentProcessorInterface>
     */
    public function getAvailable(): array;

    public function hasGateway(string $gateway): bool;

    public function getDefaultGateway(): string;

    public function register(string $identifier, PaymentProcessorInterface $processor): void;
}
