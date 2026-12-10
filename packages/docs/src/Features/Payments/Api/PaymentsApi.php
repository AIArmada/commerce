<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Payments\Api;

interface PaymentsApi
{
    /** @return class-string */
    public function paymentModelClass(): string;

    /** @param array<string, mixed> $data */
    public function recordPayment(string $docId, array $data): string;

    /** @param array<string, mixed> $data */
    public function editPayment(string $docId, string $paymentId, array $data): void;
}
