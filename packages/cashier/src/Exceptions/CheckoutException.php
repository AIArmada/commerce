<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Exceptions;

use Exception;

class CheckoutException extends Exception
{
    public static function make(string $message): self
    {
        return new self($message);
    }
}
