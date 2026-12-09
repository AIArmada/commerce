<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Exceptions;

use Exception;

class CashierException extends Exception
{
    protected ?string $gateway = null;

    public function setGateway(string $gateway): static
    {
        $this->gateway = $gateway;

        return $this;
    }

    public function gateway(): ?string
    {
        return $this->gateway;
    }
}
