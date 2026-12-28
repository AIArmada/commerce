<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Exceptions;

use AIArmada\Checkout\Data\CheckoutResult;
use RuntimeException;

final class CheckoutCompletionFailureException extends RuntimeException
{
    public function __construct(public readonly CheckoutResult $result)
    {
        parent::__construct($result->message ?? 'Checkout completion failed');
    }
}
