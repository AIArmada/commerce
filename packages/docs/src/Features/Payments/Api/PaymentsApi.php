<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Payments\Api;

interface PaymentsApi
{
    public function paymentModelClass(): string;

    /** @param array<string, mixed> $data */
    public function recordPayment(string $docId, array $data): string;

    /** @param array<string, mixed> $data */
    public function editPayment(string $docId, string $paymentId, array $data): void;

    public function findPaymentForDocument(string $docId, string $paymentId): ?string;

    public function paymentBelongsToDocument(string $docId, string $paymentId): bool;

    public function paymentDocumentId(string $paymentId): string;
}
