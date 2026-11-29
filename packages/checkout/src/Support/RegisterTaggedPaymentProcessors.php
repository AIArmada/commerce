<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Support;

use AIArmada\Checkout\Contracts\PaymentGatewayAdapterFactory;
use AIArmada\Checkout\Runtime\PaymentProcessorInterface;
use AIArmada\Checkout\Services\PaymentGatewayResolver;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentGatewayInterface;
use InvalidArgumentException;

/**
 * Registers payment processors and universal commerce-support payment gateways
 * contributed by optional or third-party packages.
 *
 * A provider package can either:
 * - bind a checkout-native `PaymentProcessorInterface` and tag it with `checkout.payment_processors`, or
 * - bind a universal `PaymentGatewayInterface` and tag it with `commerce.payment_gateways`
 *   (automatically adapted via `PaymentGatewayAdapter`).
 */
final class RegisterTaggedPaymentProcessors
{
    public const TAG = 'checkout.payment_processors';

    public const GATEWAY_TAG = 'commerce.payment_gateways';

    public function register(PaymentGatewayResolver $resolver): void
    {
        foreach (app()->tagged(self::TAG) as $processor) {
            if (! $processor instanceof PaymentProcessorInterface) {
                throw new InvalidArgumentException(
                    'Every checkout payment processor tag must resolve to an instance of ' . PaymentProcessorInterface::class . '.',
                );
            }

            $resolver->register($processor->getIdentifier(), $processor);
        }

        foreach (app()->tagged(self::GATEWAY_TAG) as $gateway) {
            if (! $gateway instanceof PaymentGatewayInterface) {
                throw new InvalidArgumentException(
                    'Every commerce payment gateway tag must resolve to an instance of ' . PaymentGatewayInterface::class . '.',
                );
            }

            if ($resolver->hasGateway($gateway->getName())) {
                continue;
            }

            $resolver->register($gateway->getName(), app(PaymentGatewayAdapterFactory::class)->make($gateway));
        }
    }
}
