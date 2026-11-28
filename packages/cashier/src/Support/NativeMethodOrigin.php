<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

use AIArmada\CashierChip\Concerns\ManagesCustomer as ChipManagesCustomer;
use AIArmada\CashierChip\Concerns\ManagesInvoices as ChipManagesInvoices;
use AIArmada\CashierChip\Concerns\ManagesPaymentMethods as ChipManagesPaymentMethods;
use AIArmada\CashierChip\Concerns\ManagesSubscriptions as ChipManagesSubscriptions;
use AIArmada\CashierChip\Concerns\PerformsCharges as ChipPerformsCharges;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Cashier\Concerns\ManagesCustomer as StripeManagesCustomer;
use Laravel\Cashier\Concerns\ManagesInvoices as StripeManagesInvoices;
use Laravel\Cashier\Concerns\ManagesPaymentMethods as StripeManagesPaymentMethods;
use Laravel\Cashier\Concerns\ManagesSubscriptions as StripeManagesSubscriptions;
use Laravel\Cashier\Concerns\PerformsCharges as StripePerformsCharges;
use ReflectionClass;
use ReflectionMethod;

/**
 * Resolve which provider trait supplied a billable method at runtime.
 *
 * A model may use both gateway traits with an explicit `insteadof`
 * resolution. Checking only `class_uses_recursive()` cannot tell which
 * implementation won, so provider adapters must compare the reflected
 * method file with the provider trait file before invoking a same-named
 * hook.
 */
final class NativeMethodOrigin
{
    /**
     * @var array<string, list<class-string>>
     */
    private const PROVIDER_TRAITS = [
        'stripe' => [
            StripePerformsCharges::class,
            StripeManagesPaymentMethods::class,
            StripeManagesInvoices::class,
            StripeManagesSubscriptions::class,
            StripeManagesCustomer::class,
        ],
        'chip' => [
            ChipPerformsCharges::class,
            ChipManagesPaymentMethods::class,
            ChipManagesInvoices::class,
            ChipManagesSubscriptions::class,
            ChipManagesCustomer::class,
        ],
    ];

    public static function providerFor(object | string $target, string $method): ?string
    {
        if (! method_exists($target, $method)) {
            return null;
        }

        $file = (new ReflectionMethod($target, $method))->getFileName();

        if (! is_string($file) || $file === '') {
            return null;
        }

        foreach (self::PROVIDER_TRAITS as $provider => $traits) {
            foreach ($traits as $trait) {
                if (! trait_exists($trait)) {
                    continue;
                }

                if ((new ReflectionClass($trait))->getFileName() === $file) {
                    return $provider;
                }
            }
        }

        return null;
    }

    public static function isProvidedBy(object | string $target, string $method, string $provider): bool
    {
        return self::providerFor($target, $method) === $provider;
    }

    /**
     * @param  list<string>  $providers
     */
    public static function assertNotProvidedByAny(object | string $target, string $method, array $providers): void
    {
        $origin = self::providerFor($target, $method);

        if ($origin !== null && in_array($origin, $providers, true)) {
            throw new AuthorizationException(sprintf(
                'Billable method [%s] resolves to the [%s] provider trait and cannot be used through this gateway.',
                $method,
                $origin,
            ));
        }
    }
}
