<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Data;

use InvalidArgumentException;

final readonly class CheckoutIntentData
{
    /**
     * @param  array<string, string>  $billing
     * @param  array<string, array<string, mixed>>  $context
     */
    public function __construct(
        public string $actorType,
        public string $actorId,
        public string $currency,
        public array $billing,
        public string $paymentGateway,
        public array $context,
    ) {
        if (mb_trim($actorType) === '' || mb_trim($actorId) === '' || mb_trim($currency) === '' || mb_trim($paymentGateway) === '') {
            throw new InvalidArgumentException('Checkout intent identity, currency and gateway are required.');
        }

        foreach (array_keys($context) as $key) {
            if (mb_trim($key) === '' || str_starts_with($key, 'checkout_')) {
                throw new InvalidArgumentException('Checkout intent context cannot overwrite reserved checkout metadata.');
            }
        }
    }
}
