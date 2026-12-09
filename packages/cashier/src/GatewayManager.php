<?php

declare(strict_types=1);

namespace AIArmada\Cashier;

use AIArmada\Cashier\Contracts\GatewayContract;
use AIArmada\Cashier\Exceptions\Gateway\GatewayNotFoundException;
use AIArmada\Chip\Services\ChipCollectService;
use Illuminate\Support\Manager;
use Laravel\Cashier\Cashier;

class GatewayManager extends Manager
{
    /**
     * @param  string  $method
     * @param  array<mixed>  $parameters
     */
    public function __call($method, $parameters): mixed
    {
        return $this->driver()->$method(...$parameters);
    }

    public function getDefaultDriver(): string
    {
        return $this->config->get('cashier.default', 'stripe');
    }

    /**
     * @throws GatewayNotFoundException
     */
    public function gateway(?string $name = null): GatewayContract
    {
        return $this->driver($name);
    }

    /**
     * @return array<string>
     */
    public function supportedGateways(): array
    {
        $gateways = array_filter(array_keys($this->config->get('cashier.gateways', [])), 'is_string');

        return array_values(array_filter(
            $gateways,
            fn (string $gateway): bool => match ($gateway) {
                'stripe' => class_exists(Cashier::class),
                'chip' => class_exists(\AIArmada\CashierChip\Billing\Cashier::class)
                    && class_exists(ChipCollectService::class),
                default => true,
            },
        ));
    }

    public function supportsGateway(string $name): bool
    {
        return in_array($name, $this->supportedGateways(), true);
    }

    /**
     * @return array<string, mixed>
     */
    public function getGatewayConfig(string $name): array
    {
        return $this->config->get("cashier.gateways.{$name}", []);
    }

    protected function createStripeDriver(): GatewayContract
    {
        if (! class_exists(Cashier::class)) {
            throw new GatewayNotFoundException(
                'Stripe gateway requires the [laravel/cashier] package. Run: composer require laravel/cashier'
            );
        }

        return $this->container->make('cashier.gateway.stripe');
    }

    protected function createChipDriver(): GatewayContract
    {
        if (! $this->supportsGateway('chip')) {
            throw new GatewayNotFoundException(
                'CHIP gateway requires the [aiarmada/cashier-chip] and [aiarmada/chip] packages.'
            );
        }

        return $this->container->make('cashier.gateway.chip');
    }
}
