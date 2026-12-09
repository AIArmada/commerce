<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Exceptions;

final class CustomerNotFoundException extends CashierException
{
    public static function create(string $gateway, string $identifier): static
    {
        $exception = new static("Customer [{$identifier}] not found on gateway [{$gateway}].");
        $exception->setGateway($gateway);

        return $exception;
    }

    public static function notCreated(string $gateway): static
    {
        $exception = new static("Customer has not been created on gateway [{$gateway}].");
        $exception->setGateway($gateway);

        return $exception;
    }
}
