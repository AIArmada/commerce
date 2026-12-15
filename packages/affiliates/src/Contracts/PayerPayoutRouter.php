<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Contracts;

interface PayerPayoutRouter
{
    public function routeReference(string $payerReference, string $methodType): string;

    public function processor(string $payerReference, string $methodType, string $routeReference): PayoutProcessorInterface;
}
